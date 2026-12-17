<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchase\StorePurchaseRequest;
use App\Http\Requests\Purchase\UpdatePurchaseRequest;
use App\Models\CylinderSize;
use App\Models\Purchase;
use App\Models\SupplierTransaction;
use App\Services\StockService;
use App\Services\SupplierLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Purchase = gas refill from the plant.
 * Empty cylinders go to the plant and come back filled; the bill is total kg x rate per kg.
 * Optionally, part or all of the bill can be paid at the time of purchase.
 *
 * Price later: a user without the "gas-purchases.price" permission (e.g. a branch user) saves only the
 * stock (supplier, invoice, cylinders). The purchase is "pending_price": stock is updated, but there is
 * no bill in the supplier ledger yet. An admin then calls set-price with the rate and optional payment.
 */
class PurchaseController extends Controller
{
    // Laravel creates these services and injects them automatically
    public function __construct(
        private StockService $stockService,
        private SupplierLedgerService $ledger,
    ) {
    }

    public function index(): JsonResponse
    {
        try {
            $purchases = Purchase::with(['supplier', 'branch:id,name,code', 'items.cylinderSize', 'payment'])
                ->where('purchase_type', Purchase::TYPE_REFILL)
                ->latest()
                ->get()
                ->each(function ($purchase) {
                    $paid = (float) ($purchase->payment?->amount ?? 0);
                    $purchase->setAttribute('paid_amount', $paid);
                    $purchase->setAttribute('due_amount', round($purchase->total_amount - $paid, 2));
                });

            return response()->json([
                'status' => true,
                'message' => 'Purchases retrieved successfully.',
                'data' => $purchases,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch purchases.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Next invoice number for a new purchase form: ?branch_id=4&type=refill|new_cylinder */
    public function nextNumber(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'type' => 'required|in:'.Purchase::TYPE_REFILL.','.Purchase::TYPE_NEW_CYLINDER,
        ]);

        try {
            return response()->json([
                'status' => true,
                'message' => 'Next invoice number.',
                'data' => ['invoice_number' => Purchase::nextInvoiceNumber((int) $filters['branch_id'], $filters['type'])],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to get the next invoice number.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StorePurchaseRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            // Priced only when the user may set prices and sent a rate; otherwise only stock is saved
            $rateType = $validated['rate_type'] ?? Purchase::RATE_PER_KG;
            $priced = $request->user()->hasPermission('gas-purchases.price') && $this->hasPrice($validated, $rateType);

            $purchase = DB::transaction(function () use ($validated, $priced, $rateType) {

                // 1. Lock the supplier so no other request changes their balance meanwhile
                $this->ledger->lockSupplier($validated['supplier_id']);

                // 2. Calculate weight, kg and price for each item (price 0 while the price is pending)
                $rows = $priced
                    ? $this->buildItemRows($validated['items'], $rateType, $validated['rate_per_kg'] ?? 0)
                    : $this->buildItemRows($validated['items'], Purchase::RATE_PER_KG, 0);
                $totalAmount = round(collect($rows)->sum('total_price'), 2);
                $paidAmount = $priced ? round((float) ($validated['paid_amount'] ?? 0), 2) : 0.0;

                // 3. Paid amount cannot be more than this purchase's bill
                $this->ensurePaidNotMoreThanTotal($paidAmount, $totalAmount);

                // 4. Create the purchase
                $purchase = Purchase::create([
                    'supplier_id' => $validated['supplier_id'],
                    'branch_id' => $validated['branch_id'],
                    'invoice_number' => $validated['invoice_number'] ?? Purchase::nextInvoiceNumber($validated['branch_id'], Purchase::TYPE_REFILL, lock: true),
                    'purchase_date' => $validated['purchase_date'],
                    'rate_per_kg' => $priced && $rateType === Purchase::RATE_PER_KG ? $validated['rate_per_kg'] : null,
                    'rate_type' => $priced ? $rateType : Purchase::RATE_PER_KG,
                    'total_kg' => collect($rows)->sum('total_kg'),
                    'total_amount' => $totalAmount,
                    'description' => $validated['description'] ?? null,
                    'status' => $priced ? Purchase::STATUS_COMPLETED : Purchase::STATUS_PENDING_PRICE,
                ]);

                // 5. Save items
                $purchase->items()->createMany($rows);

                // 6. Stock: empty down, filled up (422 if not enough empty cylinders)
                $this->stockService->syncRefill($validated['branch_id'], [], $rows);

                // Price pending: no bill in the supplier ledger until the admin sets the price
                if (! $priced) {
                    return $purchase;
                }

                // 7. Ledger debit: we now owe the supplier this bill
                SupplierTransaction::create([
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'type' => 'debit',
                    'amount' => $purchase->total_amount,
                    'transaction_date' => $purchase->purchase_date,
                    'description' => 'Purchase invoice: '.$purchase->invoice_number,
                ]);

                // 8. Ledger credit: payment made right now (if any)
                if ($paidAmount > 0) {
                    SupplierTransaction::create([
                        'supplier_id' => $purchase->supplier_id,
                        'purchase_id' => $purchase->id,
                        'type' => 'credit',
                        'amount' => $paidAmount,
                        'transaction_date' => $purchase->purchase_date,
                        'payment_method' => $validated['payment_method'],
                        'reference_no' => $validated['reference_no'] ?? null,
                        'description' => 'Payment at purchase: '.$purchase->invoice_number,
                    ]);
                }

                return $purchase;
            });

            return response()->json([
                'status' => true,
                'message' => $priced
                    ? 'Purchase created successfully.'
                    : 'Stock added. The price will be set by the admin.',
                'data' => $this->formatPurchase($purchase->id),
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
                'message' => 'Unable to create purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'Purchase invoice retrieved successfully.',
                'data' => $this->formatPurchase($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Purchase invoice not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Items, rate (per kg or per cylinder), date, description and paid_amount can be changed.
     * supplier_id and invoice_number are not in the request rules, so they never change.
     */
    public function update(UpdatePurchaseRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();
            $canPrice = $request->user()->hasPermission('gas-purchases.price');

            $current = Purchase::where('purchase_type', Purchase::TYPE_REFILL)->findOrFail($id);

            // Once the price is set, only someone who can set prices may change the purchase
            if ($current->status !== Purchase::STATUS_PENDING_PRICE && ! $canPrice) {
                return response()->json([
                    'status' => false,
                    'message' => 'This purchase already has its price. Only the admin can change it now.',
                ], 403);
            }

            DB::transaction(function () use ($validated, $id) {

                $purchase = Purchase::with(['items', 'payment'])->where('purchase_type', Purchase::TYPE_REFILL)->lockForUpdate()->findOrFail($id);
                $this->ledger->lockSupplier($purchase->supplier_id);

                // Price pending: only stock details change here (the price is set with set-price)
                if ($purchase->status === Purchase::STATUS_PENDING_PRICE) {
                    if (array_key_exists('items', $validated)) {
                        $rows = $this->buildItemRows($validated['items'], Purchase::RATE_PER_KG, 0);
                        $this->stockService->syncRefill($purchase->branch_id, $purchase->items, $rows);
                        $purchase->items()->delete();
                        $purchase->items()->createMany($rows);
                        $purchase->total_kg = collect($rows)->sum('total_kg');
                    }
                    foreach (['purchase_date', 'description'] as $field) {
                        if (array_key_exists($field, $validated)) {
                            $purchase->{$field} = $validated[$field];
                        }
                    }
                    $purchase->save();

                    return;
                }

                $rateType = $validated['rate_type'] ?? $purchase->rate_type;
                $rate = $rateType === Purchase::RATE_PER_KG ? ($validated['rate_per_kg'] ?? $purchase->rate_per_kg) : null;

                if (array_key_exists('items', $validated)) {
                    // Items changed: build new rows and apply only the difference to stock
                    if (! $this->hasPrice(['rate_per_kg' => $rate] + $validated, $rateType)) {
                        throw ValidationException::withMessages(['rate_per_kg' => $this->missingPriceMessage($rateType)]);
                    }
                    $rows = $this->buildItemRows($validated['items'], $rateType, $rate ?? 0);

                    $this->stockService->syncRefill($purchase->branch_id, $purchase->items, $rows);

                    $purchase->items()->delete();
                    $purchase->items()->createMany($rows);

                } elseif ($rateType === Purchase::RATE_PER_KG && $purchase->rate_type === Purchase::RATE_PER_KG && ! empty($validated['rate_per_kg'])) {
                    // Only the per kg rate changed: recalculate prices, stock is not affected
                    foreach ($purchase->items as $item) {
                        $item->update(['total_price' => round($item->total_kg * $rate, 2)]);
                    }
                }

                // Always recalculate totals from the items
                $items = $purchase->items()->get();
                $purchase->rate_per_kg = $rate;
                $purchase->rate_type = $rateType;
                $purchase->total_kg = $items->sum('total_kg');
                $purchase->total_amount = round($items->sum('total_price'), 2);

                if (array_key_exists('purchase_date', $validated)) {
                    $purchase->purchase_date = $validated['purchase_date'];
                }

                if (array_key_exists('description', $validated)) {
                    $purchase->description = $validated['description'];
                }

                $purchase->save();

                // Keep the ledger debit equal to the purchase total and date
                SupplierTransaction::updateOrCreate(
                    ['purchase_id' => $purchase->id, 'type' => 'debit'],
                    [
                        'supplier_id' => $purchase->supplier_id,
                        'amount' => $purchase->total_amount,
                        'transaction_date' => $purchase->purchase_date,
                        'description' => 'Purchase invoice: '.$purchase->invoice_number,
                    ]
                );

                // Payment at purchase: new amount if sent, otherwise keep the existing one
                $existingPayment = $purchase->payment;
                $paidAmount = array_key_exists('paid_amount', $validated)
                    ? round((float) $validated['paid_amount'], 2)
                    : (float) ($existingPayment?->amount ?? 0);

                $this->ensurePaidNotMoreThanTotal($paidAmount, (float) $purchase->total_amount);

                if ($paidAmount > 0) {
                    SupplierTransaction::updateOrCreate(
                        ['purchase_id' => $purchase->id, 'type' => 'credit'],
                        [
                            'supplier_id' => $purchase->supplier_id,
                            'amount' => $paidAmount,
                            'transaction_date' => $purchase->purchase_date,
                            'payment_method' => $validated['payment_method'] ?? $existingPayment?->payment_method,
                            'reference_no' => array_key_exists('reference_no', $validated)
                                ? $validated['reference_no']
                                : $existingPayment?->reference_no,
                            'description' => 'Payment at purchase: '.$purchase->invoice_number,
                        ]
                    );
                } else {
                    // paid_amount = 0 removes the payment made at purchase
                    SupplierTransaction::where('purchase_id', $purchase->id)
                        ->where('type', 'credit')
                        ->get()->each->delete();
                }

                // Advance payment is not allowed: supplier balance must not go below zero
                $this->ledger->ensureNotNegative($purchase->supplier_id, 'items');
            });

            return response()->json([
                'status' => true,
                'message' => 'Purchase updated successfully.',
                'data' => $this->formatPurchase($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Purchase invoice not found.',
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
                'message' => 'Unable to update purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Admin sets the price of a "price pending" purchase:
     * item prices and total are calculated, the bill goes into the supplier ledger,
     * an optional payment is recorded, and the purchase becomes "completed".
     */
    public function setPrice(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'rate_type' => 'nullable|in:per_kg,per_cylinder',
            'rate_per_kg' => 'required_unless:rate_type,per_cylinder|nullable|numeric|min:0.01',
            // per_cylinder: a rate for every item of the purchase
            'items' => 'required_if:rate_type,per_cylinder|array',
            'items.*.id' => 'required|integer',
            'items.*.rate_per_cylinder' => 'required|numeric|min:0.01',
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => [
                'nullable',
                Rule::requiredIf(fn () => (float) $request->input('paid_amount', 0) > 0),
                Rule::in(SupplierTransaction::PAYMENT_METHODS),
            ],
            'reference_no' => 'nullable|string|max:255',
        ]);

        try {
            DB::transaction(function () use ($validated, $id) {

                $purchase = Purchase::with('items')->where('purchase_type', Purchase::TYPE_REFILL)->lockForUpdate()->findOrFail($id);

                if ($purchase->status !== Purchase::STATUS_PENDING_PRICE) {
                    throw ValidationException::withMessages([
                        'rate_per_kg' => 'This purchase already has its price. Use Edit to change it.',
                    ]);
                }

                $this->ledger->lockSupplier($purchase->supplier_id);

                $rateType = $validated['rate_type'] ?? Purchase::RATE_PER_KG;
                $cylinderRates = collect($validated['items'] ?? [])->pluck('rate_per_cylinder', 'id');

                foreach ($purchase->items as $item) {
                    if ($rateType === Purchase::RATE_PER_CYLINDER && ! $cylinderRates->has($item->id)) {
                        throw ValidationException::withMessages(['items' => $this->missingPriceMessage($rateType)]);
                    }
                    $item->update($rateType === Purchase::RATE_PER_CYLINDER
                        ? ['rate_per_cylinder' => $cylinderRates[$item->id], 'total_price' => round($item->quantity * $cylinderRates[$item->id], 2)]
                        : ['rate_per_cylinder' => null, 'total_price' => round($item->total_kg * $validated['rate_per_kg'], 2)]);
                }

                $purchase->rate_per_kg = $rateType === Purchase::RATE_PER_KG ? $validated['rate_per_kg'] : null;
                $purchase->rate_type = $rateType;
                $purchase->total_amount = round($purchase->items()->sum('total_price'), 2);
                $purchase->status = Purchase::STATUS_COMPLETED;
                $purchase->save();

                $paidAmount = round((float) ($validated['paid_amount'] ?? 0), 2);
                $this->ensurePaidNotMoreThanTotal($paidAmount, (float) $purchase->total_amount);

                // The bill now goes into the supplier ledger
                SupplierTransaction::create([
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'type' => 'debit',
                    'amount' => $purchase->total_amount,
                    'transaction_date' => $purchase->purchase_date,
                    'description' => 'Purchase invoice: '.$purchase->invoice_number,
                ]);

                if ($paidAmount > 0) {
                    SupplierTransaction::create([
                        'supplier_id' => $purchase->supplier_id,
                        'purchase_id' => $purchase->id,
                        'type' => 'credit',
                        'amount' => $paidAmount,
                        'transaction_date' => $purchase->purchase_date,
                        'payment_method' => $validated['payment_method'],
                        'reference_no' => $validated['reference_no'] ?? null,
                        'description' => 'Payment at purchase: '.$purchase->invoice_number,
                    ]);
                }
            });

            return response()->json([
                'status' => true,
                'message' => 'Price set. The bill is now in the supplier ledger.',
                'data' => $this->formatPurchase($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Purchase invoice not found.',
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
                'message' => 'Unable to set the price.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Reverse stock, remove the purchase's ledger entries (bill and payment), then delete the purchase.
     */
    public function destroy($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {

                $purchase = Purchase::with('items')->where('purchase_type', Purchase::TYPE_REFILL)->lockForUpdate()->findOrFail($id);
                $this->ledger->lockSupplier($purchase->supplier_id);

                // Stock back as if the refill never happened (422 if those filled cylinders were sold)
                try {
                    $this->stockService->syncRefill($purchase->branch_id, $purchase->items, []);
                } catch (ValidationException $e) {
                    // Explain why, instead of only the raw stock message
                    throw ValidationException::withMessages([
                        'stock' => 'Cannot delete this purchase: its filled cylinders have already been sold or used. '.$e->getMessage(),
                    ]);
                }

                // Remove both the debit (bill) and credit (payment at purchase) of this purchase
                SupplierTransaction::where('purchase_id', $purchase->id)->get()->each->delete();

                // purchase_items has cascadeOnDelete, so items are deleted automatically
                $purchase->delete();

                // If later payments were made against this bill, deleting it would create an advance
                $this->ledger->ensureNotNegative($purchase->supplier_id, 'purchase');
            });

            return response()->json([
                'status' => true,
                'message' => 'Purchase deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Purchase invoice not found.',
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
                'message' => 'Unable to delete purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Single purchase with items, payment and summary (used by store, show and update).
     */
    private function formatPurchase($id): array
    {
        $purchase = Purchase::with(['supplier', 'branch:id,name,code', 'items.cylinderSize', 'payment'])->where('purchase_type', Purchase::TYPE_REFILL)->findOrFail($id);

        $paidAmount = (float) ($purchase->payment?->amount ?? 0);

        return [
            'id' => $purchase->id,
            'supplier' => $purchase->supplier,
            'branch' => $purchase->branch,
            'invoice_number' => $purchase->invoice_number,
            'purchase_date' => $purchase->purchase_date,
            'rate_per_kg' => $purchase->rate_per_kg,
            'rate_type' => $purchase->rate_type,
            'status' => $purchase->status,
            'description' => $purchase->description,
            'items' => $purchase->items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'cylinder_size_id' => $item->cylinder_size_id,
                    'cylinder_size' => $item->cylinderSize->name,
                    'regulator_number' => $item->regulator_number,
                    'quantity' => $item->quantity,
                    'weight' => $item->weight,
                    'total_kg' => $item->total_kg,
                    'rate_per_cylinder' => $item->rate_per_cylinder,
                    'total_price' => $item->total_price,
                ];
            }),
            'payment' => $purchase->payment ? [
                'id' => $purchase->payment->id,
                'amount' => $purchase->payment->amount,
                'payment_method' => $purchase->payment->payment_method,
                'reference_no' => $purchase->payment->reference_no,
            ] : null,
            'summary' => [
                'total_cylinders' => $purchase->items->sum('quantity'),
                'total_kg' => $purchase->total_kg,
                'rate_per_kg' => $purchase->rate_per_kg,
                'total_amount' => $purchase->total_amount,
                'paid_amount' => $paidAmount,
                'due_amount' => round($purchase->total_amount - $paidAmount, 2),
            ],
        ];
    }

    /**
     * Build database rows from the request items.
     * Weight is copied from the cylinder size into the item, so changing a size's weight later
     * does not change old purchases.
     */
    private function buildItemRows(array $items, string $rateType, float|string $rate): array
    {
        $perCylinder = $rateType === Purchase::RATE_PER_CYLINDER;

        $sizes = CylinderSize::whereIn('id', collect($items)->pluck('cylinder_size_id'))
            ->get()
            ->keyBy('id');

        return collect($items)->map(function ($item) use ($sizes, $rate, $perCylinder) {
            $weight = (float) $sizes[$item['cylinder_size_id']]->weight;
            $totalKg = round($item['quantity'] * $weight, 2);

            return [
                'cylinder_size_id' => (int) $item['cylinder_size_id'],
                'regulator_number' => (int) $item['regulator_number'],
                'quantity' => (int) $item['quantity'],
                'weight' => $weight,
                'total_kg' => $totalKg,
                'rate_per_cylinder' => $perCylinder ? (float) $item['rate_per_cylinder'] : null,
                'total_price' => round($perCylinder ? $item['quantity'] * $item['rate_per_cylinder'] : $totalKg * $rate, 2),
            ];
        })->all();
    }

    /** Per kg: the rate is given. Per cylinder: every row has its rate. */
    private function hasPrice(array $validated, string $rateType): bool
    {
        return $rateType === Purchase::RATE_PER_CYLINDER
            ? collect($validated['items'] ?? [])->every(fn ($item) => ! empty($item['rate_per_cylinder']))
            : ! empty($validated['rate_per_kg']);
    }

    private function missingPriceMessage(string $rateType): string
    {
        return $rateType === Purchase::RATE_PER_CYLINDER ? 'Enter the rate of every cylinder row.' : 'Enter the rate per kg.';
    }

    private function ensurePaidNotMoreThanTotal(float $paidAmount, float $totalAmount): void
    {
        if ($paidAmount > $totalAmount) {
            throw ValidationException::withMessages([
                'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                    .' (Rs '.number_format($totalAmount).').',
            ]);
        }
    }
}
