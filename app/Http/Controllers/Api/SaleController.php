<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sale\StoreSaleRequest;
use App\Http\Requests\Sale\UpdateSaleRequest;
use App\Models\Branch;
use App\Models\CustomerTransaction;
use App\Models\CylinderSize;
use App\Models\Sale;
use App\Services\BillTotal;
use App\Services\CustomerLedgerService;
use App\Services\ProductStockService;
use App\Services\StockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cylinder sale = registered customer takes filled cylinders and (usually) gives empties back.
 * Rate can be per cylinder or per kg. Unpaid amount goes to the customer's ledger,
 * empties not returned stay pending against the customer.
 */
class SaleController extends Controller
{
    public function __construct(
        private StockService $stockService,
        private CustomerLedgerService $ledger,
        private ProductStockService $productStock,
    ) {
    }

    /**
     * Optional filters: branch_id, customer_id, from, to
     * Example: /api/sales?branch_id=4&from=2026-11-01&to=2026-11-30
     * No branch_id = sales of all branches (admin view).
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'customer_id' => 'nullable|exists:customers,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $sales = Sale::with(['branch:id,name,code', 'customer:id,name,type,phone', 'items.cylinderSize:id,name,weight', 'items.emptyCylinderSize:id,name,weight', 'productItems.product:id,name', 'payment'])
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('sale_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('sale_date', '<=', $date))
                ->orderByDesc('sale_date')
                ->orderByDesc('id')
                ->get()
                ->each(function ($sale) {
                    $paid = (float) ($sale->payment?->amount ?? 0);
                    $sale->setAttribute('paid_amount', $paid);
                    $sale->setAttribute('due_amount', round($sale->total_amount - $paid, 2));
                    $sale->setAttribute('total_cylinders', $sale->items->sum('quantity'));
                    // Empties the customer did not return with this sale
                    $sale->setAttribute('pending_empties', $sale->items->sum(fn ($i) => $i->quantity - $i->empty_returned));
                });

            return response()->json([
                'status' => true,
                'message' => 'Sales retrieved successfully.',
                'data' => [
                    'sales' => $sales,
                    'summary' => [
                        'total_sales' => $sales->count(),
                        'total_amount' => round($sales->sum('total_amount'), 2),
                        'total_paid' => round($sales->sum('paid_amount'), 2),
                        'total_due' => round($sales->sum('due_amount'), 2),
                    ],
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch sales.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreSaleRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $sale = DB::transaction(function () use ($validated) {

                // 1. Lock branch (for the invoice number) and customer (for the ledger balance)
                $branch = Branch::lockForUpdate()->findOrFail($validated['branch_id']);
                $this->ledger->lockCustomer($validated['customer_id']);

                // 2. Calculate each item: weight from the cylinder size, price by rate type
                $rows = $this->buildItemRows($validated['items']);

                // Bill = cylinders + products sold on the same bill + optional service charges
                $productsAmount = $this->productStock->productsTotal($validated['products'] ?? []);
                $serviceCharges = round((float) ($validated['service_charges'] ?? 0), 2);
                $discount = round((float) ($validated['discount'] ?? 0), 2);
                $totalAmount = BillTotal::afterDiscount(collect($rows)->sum('total_price') + $productsAmount + $serviceCharges, $discount);
                $paidAmount = round((float) ($validated['paid_amount'] ?? 0), 2);

                // 3. Payment cannot be more than the bill (no customer advance)
                if ($paidAmount > $totalAmount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format($totalAmount).').',
                    ]);
                }

                // 4. Next invoice number for this branch, e.g. NB-0001
                $seq = (int) Sale::where('branch_id', $branch->id)->max('invoice_seq') + 1;

                $sale = Sale::create([
                    'branch_id' => $branch->id,
                    'customer_id' => $validated['customer_id'],
                    'invoice_seq' => $seq,
                    'invoice_number' => strtoupper($branch->code).'-'.str_pad($seq, 4, '0', STR_PAD_LEFT),
                    'sale_date' => $validated['sale_date'],
                    'total_amount' => $totalAmount,
                    'discount' => $discount,
                    'products_amount' => $productsAmount,
                    'service_charges' => $serviceCharges,
                    'service_note' => $serviceCharges > 0 ? ($validated['service_note'] ?? null) : null,
                    'description' => $validated['description'] ?? null,
                ]);

                $sale->items()->createMany($rows);

                // Products: branch stock goes out (422 if not enough)
                $this->productStock->syncBillProducts('sale_id', $sale, $validated['products'] ?? [], 'sold');

                // 5. Stock of this branch: filled out, empties in (422 if not enough filled cylinders)
                $this->stockService->syncSale($branch->id, [], $rows);

                // 6. Ledger debit: customer owes this bill
                CustomerTransaction::create([
                    'customer_id' => $sale->customer_id,
                    'branch_id' => $sale->branch_id,
                    'sale_id' => $sale->id,
                    'type' => 'debit',
                    'amount' => $totalAmount,
                    'transaction_date' => $sale->sale_date,
                    'description' => 'Sale invoice: '.$sale->invoice_number,
                ]);

                // 7. Ledger credit: payment received now (if any)
                if ($paidAmount > 0) {
                    CustomerTransaction::create([
                        'customer_id' => $sale->customer_id,
                        'branch_id' => $sale->branch_id,
                        'sale_id' => $sale->id,
                        'type' => 'credit',
                        'amount' => $paidAmount,
                        'transaction_date' => $sale->sale_date,
                        'payment_method' => $validated['payment_method'],
                        'reference_no' => $validated['reference_no'] ?? null,
                        'description' => 'Payment at sale: '.$sale->invoice_number,
                    ]);
                }

                return $sale;
            });

            $sale->load(['branch:id,name,code', 'customer:id,name,type,phone', 'items.cylinderSize:id,name,weight', 'items.emptyCylinderSize:id,name,weight', 'productItems.product:id,name', 'payment']);
            $paid = (float) ($sale->payment?->amount ?? 0);

            return response()->json([
                'status' => true,
                'message' => 'Sale created successfully.',
                'data' => [
                    'sale' => $sale,
                    'summary' => [
                        'total_amount' => $sale->total_amount,
                        'paid_amount' => $paid,
                        'due_amount' => round($sale->total_amount - $paid, 2),
                        'pending_empties' => $sale->items->sum(fn ($i) => $i->quantity - $i->empty_returned),
                    ],
                    'customer_balance' => $this->ledger->balance($sale->customer_id),
                ],
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Full sale (bill) — the frontend can print the receipt from this.
     */
    public function show($id): JsonResponse
    {
        try {
            $sale = Sale::with(['branch:id,name,code,phone,address', 'customer', 'items.cylinderSize:id,name,weight', 'items.emptyCylinderSize:id,name,weight', 'productItems.product:id,name', 'payment'])
                ->findOrFail($id);

            $paid = (float) ($sale->payment?->amount ?? 0);

            return response()->json([
                'status' => true,
                'message' => 'Sale retrieved successfully.',
                'data' => [
                    'sale' => $sale,
                    'summary' => [
                        'total_amount' => $sale->total_amount,
                        'paid_amount' => $paid,
                        'due_amount' => round($sale->total_amount - $paid, 2),
                        'pending_empties' => $sale->items->sum(fn ($i) => $i->quantity - $i->empty_returned),
                    ],
                    'customer_balance' => $this->ledger->balance($sale->customer_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Sale not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Items, date, description and paid_amount can be changed.
     * branch_id and customer_id are not in the request rules, so they never change.
     */
    public function update(UpdateSaleRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();

            DB::transaction(function () use ($validated, $id) {

                $sale = Sale::with(['items', 'payment'])->lockForUpdate()->findOrFail($id);
                $this->ledger->lockCustomer($sale->customer_id);

                $cylinderTotal = (float) $sale->items->sum('total_price');

                if (array_key_exists('items', $validated)) {
                    // New items replace the old ones; stock gets only the difference
                    $rows = $this->buildItemRows($validated['items']);

                    $this->stockService->syncSale($sale->branch_id, $sale->items, $rows);

                    $sale->items()->delete();
                    $sale->items()->createMany($rows);

                    $cylinderTotal = (float) collect($rows)->sum('total_price');
                }

                // Products sent: they replace the old ones; product stock gets only the difference
                if (array_key_exists('products', $validated)) {
                    $sale->products_amount = $this->productStock->syncBillProducts('sale_id', $sale, $validated['products'], 'edited');
                }

                // Service charges sent: replace the old ones (0 / empty = no service)
                if (array_key_exists('service_charges', $validated)) {
                    $sale->service_charges = round((float) ($validated['service_charges'] ?? 0), 2);
                }
                if (array_key_exists('service_note', $validated)) {
                    $sale->service_note = $validated['service_note'];
                }
                if ((float) $sale->service_charges <= 0) {
                    $sale->service_note = null;
                }

                if (array_key_exists('discount', $validated)) {
                    $sale->discount = round((float) ($validated['discount'] ?? 0), 2);
                }

                $sale->total_amount = BillTotal::afterDiscount(
                    $cylinderTotal + (float) $sale->products_amount + (float) $sale->service_charges,
                    (float) $sale->discount
                );

                if (array_key_exists('sale_date', $validated)) {
                    $sale->sale_date = $validated['sale_date'];
                }

                if (array_key_exists('description', $validated)) {
                    $sale->description = $validated['description'];
                }

                $sale->save();

                // Keep the ledger debit equal to the sale total and date
                CustomerTransaction::updateOrCreate(
                    ['sale_id' => $sale->id, 'type' => 'debit'],
                    [
                        'customer_id' => $sale->customer_id,
                        'branch_id' => $sale->branch_id,
                        'amount' => $sale->total_amount,
                        'transaction_date' => $sale->sale_date,
                        'description' => 'Sale invoice: '.$sale->invoice_number,
                    ]
                );

                // Payment at sale: new amount if sent, otherwise keep the existing one
                $existingPayment = $sale->payment;
                $paidAmount = array_key_exists('paid_amount', $validated)
                    ? round((float) $validated['paid_amount'], 2)
                    : (float) ($existingPayment?->amount ?? 0);

                if ($paidAmount > (float) $sale->total_amount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format($sale->total_amount).').',
                    ]);
                }

                if ($paidAmount > 0) {
                    CustomerTransaction::updateOrCreate(
                        ['sale_id' => $sale->id, 'type' => 'credit'],
                        [
                            'customer_id' => $sale->customer_id,
                            'branch_id' => $sale->branch_id,
                            'amount' => $paidAmount,
                            'transaction_date' => $sale->sale_date,
                            'payment_method' => $validated['payment_method'] ?? $existingPayment?->payment_method,
                            'reference_no' => array_key_exists('reference_no', $validated)
                                ? $validated['reference_no']
                                : $existingPayment?->reference_no,
                            'description' => 'Payment at sale: '.$sale->invoice_number,
                        ]
                    );
                } else {
                    // paid_amount = 0 removes the payment received at sale
                    CustomerTransaction::where('sale_id', $sale->id)->where('type', 'credit')->get()->each->delete();
                }

                // No customer advance: balance must not go below zero
                $this->ledger->ensureNotNegative($sale->customer_id, 'items');

                // Empties already returned later cannot become more than what is now pending
                $this->ledger->ensurePendingNotNegative($sale->customer_id);
            });

            $sale = Sale::with(['branch:id,name,code', 'customer:id,name,type,phone', 'items.cylinderSize:id,name,weight', 'items.emptyCylinderSize:id,name,weight', 'productItems.product:id,name', 'payment'])
                ->findOrFail($id);
            $paid = (float) ($sale->payment?->amount ?? 0);

            return response()->json([
                'status' => true,
                'message' => 'Sale updated successfully.',
                'data' => [
                    'sale' => $sale,
                    'summary' => [
                        'total_amount' => $sale->total_amount,
                        'paid_amount' => $paid,
                        'due_amount' => round($sale->total_amount - $paid, 2),
                        'pending_empties' => $sale->items->sum(fn ($i) => $i->quantity - $i->empty_returned),
                    ],
                    'customer_balance' => $this->ledger->balance($sale->customer_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Sale not found.',
            ], 404);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Reverse stock (filled back, empties out), remove the sale's ledger entries, then delete the sale.
     */
    public function destroy($id): JsonResponse
    {
        try {
            $customerId = DB::transaction(function () use ($id) {

                $sale = Sale::with('items')->lockForUpdate()->findOrFail($id);
                $this->ledger->lockCustomer($sale->customer_id);

                // Stock back as if the sale never happened
                // (422 if the returned empties were already sent to the plant for refill)
                $this->stockService->syncSale($sale->branch_id, $sale->items, []);

                // Products sold on this bill go back to the branch stock
                $this->productStock->syncBillProducts('sale_id', $sale, [], 'deleted');

                // Remove both the bill (debit) and payment at sale (credit)
                CustomerTransaction::where('sale_id', $sale->id)->get()->each->delete();

                // sale_items has cascadeOnDelete, so items are deleted automatically
                $sale->delete();

                // If later payments were made against this bill, deleting it would create an advance
                $this->ledger->ensureNotNegative($sale->customer_id, 'sale');
                $this->ledger->ensurePendingNotNegative($sale->customer_id, 'sale');

                return $sale->customer_id;
            });

            return response()->json([
                'status' => true,
                'message' => 'Sale deleted successfully.',
                'data' => [
                    'customer_balance' => $this->ledger->balance($customerId),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Sale not found.',
            ], 404);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Calculation helper (used by store and update so the formula lives in one place).
     * Weight is copied from the cylinder size so changing a size later does not change old sales.
     * per_kg: quantity x weight x rate | per_cylinder: quantity x rate
     */
    private function buildItemRows(array $items): array
    {
        $sizes = CylinderSize::whereIn('id', collect($items)->pluck('cylinder_size_id'))
            ->get()
            ->keyBy('id');

        return collect($items)->map(function ($item) use ($sizes) {
            $weight = (float) $sizes[$item['cylinder_size_id']]->weight;
            $totalKg = round($item['quantity'] * $weight, 2);

            $totalPrice = $item['rate_type'] === 'per_kg'
                ? round($totalKg * $item['rate'], 2)
                : round($item['quantity'] * $item['rate'], 2);

            return [
                'cylinder_size_id' => (int) $item['cylinder_size_id'],
                'regulator_number' => (int) $item['regulator_number'],
                'sale_for' => $item['sale_for'],
                'quantity' => (int) $item['quantity'],
                'rate_type' => $item['rate_type'],
                'rate' => $item['rate'],
                'weight' => $weight,
                'total_kg' => $totalKg,
                'total_price' => $totalPrice,
                'empty_returned' => (int) $item['empty_returned'],
                // Record only (stock still uses the sold size): the customer's cylinder, when different
                'empty_cylinder_size_id' => ! empty($item['empty_cylinder_size_id']) ? (int) $item['empty_cylinder_size_id'] : null,
                'empty_regulator_number' => ! empty($item['empty_regulator_number']) ? (int) $item['empty_regulator_number'] : null,
            ];
        })->all();
    }
}
