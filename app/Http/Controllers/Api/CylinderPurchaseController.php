<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CylinderPurchase\StoreCylinderPurchaseRequest;
use App\Http\Requests\CylinderPurchase\UpdateCylinderPurchaseRequest;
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
 * New cylinder purchase: buying new cylinders (filled or empty) from the plant or any vendor.
 * Nothing goes out; cylinders only come into the branch stock.
 * Bill per item = quantity x (cylinder_price + gas_price).
 * Uses the same purchases table (purchase_type = new_cylinder) and the same supplier ledger as refills.
 *
 * Price later: a user without the "cylinder-purchases.price" permission (e.g. a branch user) saves only
 * the cylinders. The purchase is "pending_price": stock goes up, no bill in the supplier ledger yet.
 * An admin then calls set-price with the price of every row and an optional payment.
 */
class CylinderPurchaseController extends Controller
{
    private const RELATIONS = ['supplier:id,name,phone', 'branch:id,name,code', 'items.cylinderSize:id,name,weight', 'payment'];

    public function __construct(
        private StockService $stockService,
        private SupplierLedgerService $ledger,
    ) {
    }

    public function index(): JsonResponse
    {
        try {
            $purchases = Purchase::with(self::RELATIONS)
                ->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)
                ->latest()
                ->get()
                ->each(function ($purchase) {
                    $paid = (float) ($purchase->payment?->amount ?? 0);
                    $purchase->setAttribute('paid_amount', $paid);
                    $purchase->setAttribute('due_amount', round($purchase->total_amount - $paid, 2));
                    $purchase->setAttribute('total_cylinders', $purchase->items->sum('quantity'));
                });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder purchases retrieved successfully.',
                'data' => $purchases,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cylinder purchases.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreCylinderPurchaseRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            // Priced only when the user may set prices and every row has a cylinder price
            $priced = $request->user()->hasPermission('cylinder-purchases.price')
                && collect($validated['items'])->every(fn ($item) => isset($item['cylinder_price']) && $item['cylinder_price'] !== '');

            $purchase = DB::transaction(function () use ($validated, $priced) {

                // 1. Lock the supplier so no other request changes their balance meanwhile
                $this->ledger->lockSupplier($validated['supplier_id']);

                // 2. Calculate kg and price for each item (no price while the price is pending)
                $rows = $this->buildItemRows($validated['items'], $priced);
                $totalAmount = round(collect($rows)->sum('total_price'), 2);
                $paidAmount = $priced ? round((float) ($validated['paid_amount'] ?? 0), 2) : 0.0;

                // 3. Paid amount cannot be more than the bill
                if ($paidAmount > $totalAmount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format($totalAmount).').',
                    ]);
                }

                // 4. Create the purchase
                $purchase = Purchase::create([
                    'purchase_type' => Purchase::TYPE_NEW_CYLINDER,
                    'supplier_id' => $validated['supplier_id'],
                    'branch_id' => $validated['branch_id'],
                    'invoice_number' => $validated['invoice_number'] ?? Purchase::nextInvoiceNumber($validated['branch_id'], Purchase::TYPE_NEW_CYLINDER, lock: true),
                    'purchase_date' => $validated['purchase_date'],
                    'rate_per_kg' => null,
                    'total_kg' => collect($rows)->sum('total_kg'),
                    'total_amount' => $totalAmount,
                    'description' => $validated['description'] ?? null,
                    'status' => $priced ? Purchase::STATUS_COMPLETED : Purchase::STATUS_PENDING_PRICE,
                ]);

                // 5. Save items
                $purchase->items()->createMany($rows);

                // 6. Stock: filled / empty go up in this branch
                $this->stockService->syncNewCylinders($validated['branch_id'], [], $rows);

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
                    'description' => 'New cylinders invoice: '.$purchase->invoice_number,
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
                    ? 'Cylinder purchase created successfully.'
                    : 'Cylinders added to stock. The price will be set by the admin.',
                'data' => $purchase->load(self::RELATIONS),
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
                'message' => 'Unable to create cylinder purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $purchase = Purchase::with(self::RELATIONS)
                ->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)
                ->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Cylinder purchase retrieved successfully.',
                'data' => $purchase,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder purchase not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cylinder purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Date, description, items and payment at purchase can be changed.
     */
    public function update(UpdateCylinderPurchaseRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();
            $canPrice = $request->user()->hasPermission('cylinder-purchases.price');

            $current = Purchase::where('purchase_type', Purchase::TYPE_NEW_CYLINDER)->findOrFail($id);

            // Once the price is set, only someone who can set prices may change the purchase
            if ($current->status !== Purchase::STATUS_PENDING_PRICE && ! $canPrice) {
                return response()->json([
                    'status' => false,
                    'message' => 'This purchase already has its price. Only the admin can change it now.',
                ], 403);
            }

            DB::transaction(function () use ($validated, $id) {

                $purchase = Purchase::with(['items', 'payment'])
                    ->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)
                    ->lockForUpdate()
                    ->findOrFail($id);
                $this->ledger->lockSupplier($purchase->supplier_id);

                // Price pending: only stock details change here (the price is set with set-price)
                if ($purchase->status === Purchase::STATUS_PENDING_PRICE) {
                    if (array_key_exists('items', $validated)) {
                        $rows = $this->buildItemRows($validated['items'], false);
                        $this->stockService->syncNewCylinders($purchase->branch_id, $purchase->items, $rows);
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

                // A priced purchase needs a price on every row
                if (array_key_exists('items', $validated)
                    && collect($validated['items'])->contains(fn ($item) => ! isset($item['cylinder_price']) || $item['cylinder_price'] === '')) {
                    throw ValidationException::withMessages([
                        'items' => 'Enter the cylinder price for every row.',
                    ]);
                }

                if (array_key_exists('items', $validated)) {
                    // Apply only the stock difference between old and new items
                    $rows = $this->buildItemRows($validated['items']);
                    $this->stockService->syncNewCylinders($purchase->branch_id, $purchase->items, $rows);

                    $purchase->items()->delete();
                    $purchase->items()->createMany($rows);

                    $purchase->total_kg = collect($rows)->sum('total_kg');
                    $purchase->total_amount = round(collect($rows)->sum('total_price'), 2);
                }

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
                        'description' => 'New cylinders invoice: '.$purchase->invoice_number,
                    ]
                );

                // Payment at purchase: new amount if sent, otherwise keep the existing one
                $existingPayment = $purchase->payment;
                $paidAmount = array_key_exists('paid_amount', $validated)
                    ? round((float) $validated['paid_amount'], 2)
                    : (float) ($existingPayment?->amount ?? 0);

                if ($paidAmount > (float) $purchase->total_amount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format((float) $purchase->total_amount).').',
                    ]);
                }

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
                    SupplierTransaction::where('purchase_id', $purchase->id)->where('type', 'credit')->get()->each->delete();
                }

                // Advance payment is not allowed: supplier balance must not go below zero
                $this->ledger->ensureNotNegative($purchase->supplier_id, 'items');
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder purchase updated successfully.',
                'data' => Purchase::with(self::RELATIONS)->find($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder purchase not found.',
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
                'message' => 'Unable to update cylinder purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Admin sets the prices of a "price pending" purchase (one price per row):
     * totals are calculated, the bill goes into the supplier ledger, an optional payment is recorded,
     * and the purchase becomes "completed".
     */
    public function setPrice(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer|distinct',
            'items.*.cylinder_price' => 'required|numeric|min:0',
            'items.*.gas_price' => 'nullable|numeric|min:0',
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

                $purchase = Purchase::with('items')
                    ->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)
                    ->lockForUpdate()
                    ->findOrFail($id);

                if ($purchase->status !== Purchase::STATUS_PENDING_PRICE) {
                    throw ValidationException::withMessages([
                        'items' => 'This purchase already has its price. Use Edit to change it.',
                    ]);
                }

                // Every row of the purchase needs a price, and only its own rows
                $prices = collect($validated['items'])->keyBy('id');
                if ($prices->keys()->sort()->values()->all() !== $purchase->items->pluck('id')->sort()->values()->all()) {
                    throw ValidationException::withMessages([
                        'items' => 'Enter a price for every row of this purchase.',
                    ]);
                }

                $this->ledger->lockSupplier($purchase->supplier_id);

                foreach ($purchase->items as $item) {
                    $price = $prices[$item->id];
                    $cylinderPrice = round((float) $price['cylinder_price'], 2);
                    $gasPrice = $item->condition === 'filled' ? round((float) ($price['gas_price'] ?? 0), 2) : 0.0;

                    $item->update([
                        'cylinder_price' => $cylinderPrice,
                        'gas_price' => $gasPrice,
                        'total_price' => round($item->quantity * ($cylinderPrice + $gasPrice), 2),
                    ]);
                }

                $purchase->total_amount = round($purchase->items()->sum('total_price'), 2);
                $purchase->status = Purchase::STATUS_COMPLETED;
                $purchase->save();

                $paidAmount = round((float) ($validated['paid_amount'] ?? 0), 2);
                if ($paidAmount > (float) $purchase->total_amount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format((float) $purchase->total_amount).').',
                    ]);
                }

                // The bill now goes into the supplier ledger
                SupplierTransaction::create([
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'type' => 'debit',
                    'amount' => $purchase->total_amount,
                    'transaction_date' => $purchase->purchase_date,
                    'description' => 'New cylinders invoice: '.$purchase->invoice_number,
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
                'data' => Purchase::with(self::RELATIONS)->find($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder purchase not found.',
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
     * Remove the cylinders from stock, remove the ledger entries, then delete the purchase.
     */
    public function destroy($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {

                $purchase = Purchase::with('items')
                    ->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)
                    ->lockForUpdate()
                    ->findOrFail($id);
                $this->ledger->lockSupplier($purchase->supplier_id);

                // 422 if those cylinders are no longer in stock (sold / used)
                try {
                    $this->stockService->syncNewCylinders($purchase->branch_id, $purchase->items, []);
                } catch (ValidationException $e) {
                    // Explain why, instead of only the raw stock message
                    throw ValidationException::withMessages([
                        'stock' => 'Cannot delete this purchase: these cylinders have already been sold or used. '.$e->getMessage(),
                    ]);
                }

                SupplierTransaction::where('purchase_id', $purchase->id)->get()->each->delete();

                // purchase_items has cascadeOnDelete
                $purchase->delete();

                // If later payments were made against this bill, deleting it would create an advance
                $this->ledger->ensureNotNegative($purchase->supplier_id, 'purchase');
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder purchase deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder purchase not found.',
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
                'message' => 'Unable to delete cylinder purchase.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Build item rows. Weight is copied from the size so later weight changes don't touch old bills.
     * Gas kg is counted only for filled cylinders; empty cylinders have no gas price.
     */
    private function buildItemRows(array $items, bool $withPrice = true): array
    {
        $sizes = CylinderSize::whereIn('id', collect($items)->pluck('cylinder_size_id'))->get()->keyBy('id');

        return collect($items)->map(function ($item) use ($sizes, $withPrice) {
            $isFilled = $item['condition'] === 'filled';
            $weight = (float) $sizes[$item['cylinder_size_id']]->weight;
            $quantity = (int) $item['quantity'];
            // Without price (price pending): prices stay empty and the row total is 0
            $cylinderPrice = $withPrice ? round((float) $item['cylinder_price'], 2) : null;
            $gasPrice = $withPrice && $isFilled ? round((float) ($item['gas_price'] ?? 0), 2) : ($withPrice ? 0.0 : null);

            return [
                'cylinder_size_id' => (int) $item['cylinder_size_id'],
                'regulator_number' => (int) $item['regulator_number'],
                'condition' => $item['condition'],
                'quantity' => $quantity,
                'weight' => $weight,
                'total_kg' => $isFilled ? round($quantity * $weight, 2) : 0,
                'cylinder_price' => $cylinderPrice,
                'gas_price' => $gasPrice,
                'total_price' => $withPrice ? round($quantity * ($cylinderPrice + $gasPrice), 2) : 0,
            ];
        })->all();
    }
}
