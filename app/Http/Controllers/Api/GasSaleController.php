<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\GasSale\StoreGasSaleRequest;
use App\Http\Requests\GasSale\UpdateGasSaleRequest;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\GasSale;
use App\Services\BillTotal;
use App\Services\CustomerLedgerService;
use App\Services\OpenCylinderService;
use App\Services\ProductStockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Parchun sale = loose gas sold by kg into the buyer's own cylinder.
 * - Walk-in (no customer): pays the full amount at once.
 * - Registered customer: may pay part; the rest goes to their ledger.
 * The gas comes out of the branch's open cylinders (OpenCylinderService): oldest first,
 * a finished cylinder goes back to stock as empty automatically.
 * Products (regulator, pipe ...) can be sold on the same bill; quantity_kg can be 0 for a products-only bill.
 */
class GasSaleController extends Controller
{
    public function __construct(
        private CustomerLedgerService $ledger,
        private OpenCylinderService $openCylinders,
        private ProductStockService $productStock,
    ) {
    }

    /**
     * Optional filters: branch_id, customer_id, walk_in (1 = only unregistered walk-ins), from, to
     * No branch_id = all branches (admin view).
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'customer_id' => 'nullable|exists:customers,id',
            'walk_in' => 'nullable|boolean',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $gasSales = GasSale::with(['branch:id,name,code', 'customer:id,name,type,phone', 'productItems.product:id,name'])
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
                ->when(! empty($filters['walk_in']), fn ($q) => $q->whereNull('customer_id'))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('sale_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('sale_date', '<=', $date))
                ->orderByDesc('sale_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Parchun sales retrieved successfully.',
                'data' => [
                    'gas_sales' => $gasSales,
                    'summary' => [
                        'total_sales' => $gasSales->count(),
                        'total_kg' => round($gasSales->sum('quantity_kg'), 3),
                        'total_amount' => round($gasSales->sum('total_amount'), 2),
                        'total_paid' => round($gasSales->sum('paid_amount'), 2),
                        'total_due' => round($gasSales->sum('total_amount') - $gasSales->sum('paid_amount'), 2),
                    ],
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch parchun sales.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreGasSaleRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $customerId = $validated['customer_id'] ?? null;

            $gasSale = DB::transaction(function () use ($validated, &$customerId) {

                // Lock branch (for the invoice number)
                $branch = Branch::lockForUpdate()->findOrFail($validated['branch_id']);

                // Walk-in registered on the spot: create the customer first, then the sale goes to their ledger
                if (! empty($validated['new_customer'])) {
                    $customer = Customer::create([
                        'branch_id' => $branch->id,   // the customer belongs to the branch that sold
                        'name' => $validated['new_customer']['name'],
                        'phone' => $validated['new_customer']['phone'],
                        'type' => $validated['new_customer']['type'] ?? 'parchun',
                        'address' => $validated['new_customer']['address'] ?? null,
                    ]);
                    $customerId = $customer->id;

                    // Old dues: the same ledger row as on the Customers page
                    $opening = round((float) ($validated['new_customer']['opening_balance'] ?? 0), 2);
                    if ($opening > 0) {
                        CustomerTransaction::create([
                            'customer_id' => $customer->id,
                            'type' => 'debit',
                            'amount' => $opening,
                            'transaction_date' => $customer->created_at->toDateString(),
                            'description' => 'Opening balance (old dues)',
                            'is_opening' => true,
                        ]);
                    }
                }

                // Lock the customer (for the ledger balance)
                if ($customerId) {
                    $this->ledger->lockCustomer($customerId);
                }

                // Bill = gas + products sold on the same bill + optional service charges
                $productsAmount = $this->productStock->productsTotal($validated['products'] ?? []);
                $serviceCharges = round((float) ($validated['service_charges'] ?? 0), 2);

                if ((float) $validated['quantity_kg'] <= 0 && empty($validated['products']) && $serviceCharges <= 0) {
                    throw ValidationException::withMessages([
                        'quantity_kg' => 'Enter the gas quantity, add a product or add service charges.',
                    ]);
                }

                $discount = round((float) ($validated['discount'] ?? 0), 2);
                $totalAmount = BillTotal::afterDiscount($validated['quantity_kg'] * $validated['rate'] + $productsAmount + $serviceCharges, $discount);

                // Walk-in pays in full; a customer may pay part (but not more than the bill)
                $paidAmount = $customerId ? round((float) ($validated['paid_amount'] ?? 0), 2) : $totalAmount;

                if ($paidAmount > $totalAmount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format($totalAmount).').',
                    ]);
                }

                // Next gas invoice number for this branch, e.g. NB-G0001
                $seq = (int) GasSale::where('branch_id', $branch->id)->max('invoice_seq') + 1;

                $gasSale = GasSale::create([
                    'branch_id' => $branch->id,
                    'customer_id' => $customerId,
                    'invoice_seq' => $seq,
                    'invoice_number' => strtoupper($branch->code).'-G'.str_pad($seq, 4, '0', STR_PAD_LEFT),
                    'sale_date' => $validated['sale_date'],
                    'quantity_kg' => $validated['quantity_kg'],
                    'rate' => $validated['rate'],
                    'total_amount' => $totalAmount,
                    'discount' => $discount,
                    'products_amount' => $productsAmount,
                    'service_charges' => $serviceCharges,
                    'service_note' => $serviceCharges > 0 ? ($validated['service_note'] ?? null) : null,
                    'paid_amount' => $paidAmount,
                    'payment_method' => $paidAmount > 0 ? $validated['payment_method'] : null,
                    'reference_no' => $paidAmount > 0 ? ($validated['reference_no'] ?? null) : null,
                    'description' => $validated['description'] ?? null,
                ]);

                // Take the kg out of the branch's open cylinders (422 if not enough gas is open)
                if ((float) $gasSale->quantity_kg > 0) {
                    $this->openCylinders->allocate($gasSale);
                }

                // Products: branch stock goes out (422 if not enough)
                $this->productStock->syncBillProducts('gas_sale_id', $gasSale, $validated['products'] ?? [], 'sold');

                // Registered customer: bill and payment go to their ledger
                if ($customerId) {
                    CustomerTransaction::create([
                        'customer_id' => $customerId,
                        'branch_id' => $branch->id,
                        'gas_sale_id' => $gasSale->id,
                        'type' => 'debit',
                        'amount' => $totalAmount,
                        'transaction_date' => $gasSale->sale_date,
                        'description' => 'Parchun sale: '.$gasSale->invoice_number,
                    ]);

                    if ($paidAmount > 0) {
                        CustomerTransaction::create([
                            'customer_id' => $customerId,
                            'branch_id' => $branch->id,
                            'gas_sale_id' => $gasSale->id,
                            'type' => 'credit',
                            'amount' => $paidAmount,
                            'transaction_date' => $gasSale->sale_date,
                            'payment_method' => $gasSale->payment_method,
                            'reference_no' => $gasSale->reference_no,
                            'description' => 'Payment at parchun sale: '.$gasSale->invoice_number,
                        ]);
                    }
                }

                return $gasSale;
            });

            return response()->json([
                'status' => true,
                'message' => 'Parchun sale created successfully.',
                'data' => [
                    'gas_sale' => $gasSale->load(['branch:id,name,code', 'customer:id,name,type,phone', 'productItems.product:id,name']),
                    'due_amount' => round($gasSale->total_amount - $gasSale->paid_amount, 2),
                    'customer_balance' => $customerId ? $this->ledger->balance($customerId) : null,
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
                'message' => 'Unable to create parchun sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $gasSale = GasSale::with(['branch:id,name,code,phone,address', 'customer', 'productItems.product:id,name'])->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Parchun sale retrieved successfully.',
                'data' => [
                    'gas_sale' => $gasSale,
                    'due_amount' => round($gasSale->total_amount - $gasSale->paid_amount, 2),
                    'customer_balance' => $gasSale->customer_id ? $this->ledger->balance($gasSale->customer_id) : null,
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Parchun sale not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch parchun sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * quantity_kg, rate, date, description and (for customers) paid_amount can be changed.
     * branch_id and customer_id never change.
     */
    public function update(UpdateGasSaleRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();

            DB::transaction(function () use ($validated, $id) {

                $gasSale = GasSale::lockForUpdate()->findOrFail($id);
                if ($gasSale->customer_id) {
                    $this->ledger->lockCustomer($gasSale->customer_id);
                }

                $oldKg = (float) $gasSale->quantity_kg;
                // Sales made before open cylinders existed have no allocations: their gas is not moved.
                // A products-only bill (0 kg) is always new, so its gas is tracked.
                $tracked = $gasSale->allocations()->exists() || $oldKg <= 0;

                $gasSale->quantity_kg = $validated['quantity_kg'] ?? $gasSale->quantity_kg;
                $gasSale->rate = $validated['rate'] ?? $gasSale->rate;

                // Products sent: they replace the old ones; product stock gets only the difference
                if (array_key_exists('products', $validated)) {
                    $gasSale->products_amount = $this->productStock->syncBillProducts('gas_sale_id', $gasSale, $validated['products'], 'edited');
                }

                // Service charges sent: replace the old ones (0 / empty = no service)
                if (array_key_exists('service_charges', $validated)) {
                    $gasSale->service_charges = round((float) ($validated['service_charges'] ?? 0), 2);
                }
                if (array_key_exists('service_note', $validated)) {
                    $gasSale->service_note = $validated['service_note'];
                }
                if ((float) $gasSale->service_charges <= 0) {
                    $gasSale->service_note = null;
                }

                if ((float) $gasSale->quantity_kg <= 0 && ! $gasSale->productItems()->exists() && (float) $gasSale->service_charges <= 0) {
                    throw ValidationException::withMessages([
                        'quantity_kg' => 'Enter the gas quantity, add a product or add service charges.',
                    ]);
                }

                if (array_key_exists('discount', $validated)) {
                    $gasSale->discount = round((float) ($validated['discount'] ?? 0), 2);
                }

                $gasSale->total_amount = BillTotal::afterDiscount(
                    $gasSale->quantity_kg * $gasSale->rate + (float) $gasSale->products_amount + (float) $gasSale->service_charges,
                    (float) $gasSale->discount
                );

                if (array_key_exists('sale_date', $validated)) {
                    $gasSale->sale_date = $validated['sale_date'];
                }

                if (array_key_exists('description', $validated)) {
                    $gasSale->description = $validated['description'];
                }

                // Walk-in always paid in full; customer: new paid_amount if sent, otherwise keep it
                $paidAmount = ! $gasSale->customer_id
                    ? (float) $gasSale->total_amount
                    : (array_key_exists('paid_amount', $validated) ? round((float) $validated['paid_amount'], 2) : (float) $gasSale->paid_amount);

                if ($paidAmount > (float) $gasSale->total_amount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format($gasSale->total_amount).').',
                    ]);
                }

                $gasSale->paid_amount = $paidAmount;
                $gasSale->payment_method = $paidAmount > 0 ? ($validated['payment_method'] ?? $gasSale->payment_method) : null;

                if (array_key_exists('reference_no', $validated)) {
                    $gasSale->reference_no = $validated['reference_no'];
                }

                $gasSale->save();

                // kg changed: put the old kg back, then take the new kg (oldest open cylinder first)
                if ($tracked && round($oldKg, 3) !== round((float) $gasSale->quantity_kg, 3)) {
                    $this->openCylinders->release($gasSale);
                    $this->openCylinders->allocate($gasSale->refresh());
                }

                // Registered customer: keep ledger equal to the parchun sale
                if ($gasSale->customer_id) {
                    CustomerTransaction::updateOrCreate(
                        ['gas_sale_id' => $gasSale->id, 'type' => 'debit'],
                        [
                            'customer_id' => $gasSale->customer_id,
                            'branch_id' => $gasSale->branch_id,
                            'amount' => $gasSale->total_amount,
                            'transaction_date' => $gasSale->sale_date,
                            'description' => 'Parchun sale: '.$gasSale->invoice_number,
                        ]
                    );

                    if ($paidAmount > 0) {
                        CustomerTransaction::updateOrCreate(
                            ['gas_sale_id' => $gasSale->id, 'type' => 'credit'],
                            [
                                'customer_id' => $gasSale->customer_id,
                                'branch_id' => $gasSale->branch_id,
                                'amount' => $paidAmount,
                                'transaction_date' => $gasSale->sale_date,
                                'payment_method' => $gasSale->payment_method,
                                'reference_no' => $gasSale->reference_no,
                                'description' => 'Payment at parchun sale: '.$gasSale->invoice_number,
                            ]
                        );
                    } else {
                        CustomerTransaction::where('gas_sale_id', $gasSale->id)->where('type', 'credit')->get()->each->delete();
                    }

                    // No customer advance
                    $this->ledger->ensureNotNegative($gasSale->customer_id, 'quantity_kg');
                }
            });

            $gasSale = GasSale::with(['branch:id,name,code', 'customer:id,name,type,phone', 'productItems.product:id,name'])->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Parchun sale updated successfully.',
                'data' => [
                    'gas_sale' => $gasSale,
                    'due_amount' => round($gasSale->total_amount - $gasSale->paid_amount, 2),
                    'customer_balance' => $gasSale->customer_id ? $this->ledger->balance($gasSale->customer_id) : null,
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Parchun sale not found.',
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
                'message' => 'Unable to update parchun sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {

                $gasSale = GasSale::lockForUpdate()->findOrFail($id);

                // Gas goes back into the open cylinder it came from
                $this->openCylinders->release($gasSale);

                // Products sold on this bill go back to the branch stock
                $this->productStock->syncBillProducts('gas_sale_id', $gasSale, [], 'deleted');

                if ($gasSale->customer_id) {
                    $this->ledger->lockCustomer($gasSale->customer_id);
                    CustomerTransaction::where('gas_sale_id', $gasSale->id)->get()->each->delete();
                }

                $gasSale->delete();

                // If the customer paid later against this bill, deleting it would create an advance
                if ($gasSale->customer_id) {
                    $this->ledger->ensureNotNegative($gasSale->customer_id, 'gas_sale');
                }
            });

            return response()->json([
                'status' => true,
                'message' => 'Parchun sale deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Parchun sale not found.',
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
                'message' => 'Unable to delete parchun sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
