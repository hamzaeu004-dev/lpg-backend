<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductSale\StoreProductSaleRequest;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\ProductSale;
use App\Services\BillTotal;
use App\Services\CustomerLedgerService;
use App\Services\ProductStockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Product sale = only products sold (spare parts, regulator, pipe ...), started from the Products page.
 * - Walk-in (no customer): pays the full amount at once.
 * - Registered customer: may pay part; the rest goes to their ledger.
 * Branch product stock goes out (ProductStockService); invoice number like NB-P0001.
 */
class ProductSaleController extends Controller
{
    public function __construct(
        private CustomerLedgerService $ledger,
        private ProductStockService $productStock,
    ) {
    }

    public function store(StoreProductSaleRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $customerId = $validated['customer_id'] ?? null;

            $productSale = DB::transaction(function () use ($validated, &$customerId) {

                // Lock branch (for the invoice number)
                $branch = Branch::lockForUpdate()->findOrFail($validated['branch_id']);

                // Walk-in registered on the spot: create the customer first, then the sale goes to their ledger
                if (! empty($validated['new_customer'])) {
                    $customerId = Customer::create([
                        'branch_id' => $branch->id,   // the customer belongs to the branch that sold
                        'name' => $validated['new_customer']['name'],
                        'phone' => $validated['new_customer']['phone'],
                        'type' => $validated['new_customer']['type'] ?? 'domestic',
                        'address' => $validated['new_customer']['address'] ?? null,
                    ])->id;
                }

                // Lock the customer (for the ledger balance)
                if ($customerId) {
                    $this->ledger->lockCustomer($customerId);
                }

                $discount = round((float) ($validated['discount'] ?? 0), 2);
                $totalAmount = BillTotal::afterDiscount($this->productStock->productsTotal($validated['products']), $discount);

                // Walk-in pays in full; a customer may pay part (but not more than the bill)
                $paidAmount = $customerId ? round((float) ($validated['paid_amount'] ?? 0), 2) : $totalAmount;

                if ($paidAmount > $totalAmount) {
                    throw ValidationException::withMessages([
                        'paid_amount' => 'Paid amount Rs '.number_format($paidAmount).' cannot be more than the bill'
                            .' (Rs '.number_format($totalAmount).').',
                    ]);
                }

                // Next product invoice number for this branch, e.g. NB-P0001
                $seq = (int) ProductSale::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->max('invoice_seq') + 1;

                $productSale = ProductSale::create([
                    'branch_id' => $branch->id,
                    'customer_id' => $customerId,
                    'invoice_seq' => $seq,
                    'invoice_number' => strtoupper($branch->code).'-P'.str_pad($seq, 4, '0', STR_PAD_LEFT),
                    'sale_date' => $validated['sale_date'],
                    'total_amount' => $totalAmount,
                    'discount' => $discount,
                    'paid_amount' => $paidAmount,
                    'payment_method' => $paidAmount > 0 ? $validated['payment_method'] : null,
                    'reference_no' => $paidAmount > 0 ? ($validated['reference_no'] ?? null) : null,
                    'description' => $validated['description'] ?? null,
                    'user_id' => auth()->id(),
                ]);

                // Branch stock goes out (422 if not enough or a product is inactive)
                $this->productStock->syncBillProducts('product_sale_id', $productSale, $validated['products'], 'sold');

                // Registered customer: bill and payment go to their ledger
                if ($customerId) {
                    CustomerTransaction::create([
                        'customer_id' => $customerId,
                        'branch_id' => $branch->id,
                        'product_sale_id' => $productSale->id,
                        'type' => 'debit',
                        'amount' => $totalAmount,
                        'transaction_date' => $productSale->sale_date,
                        'description' => 'Product sale: '.$productSale->invoice_number,
                    ]);

                    if ($paidAmount > 0) {
                        CustomerTransaction::create([
                            'customer_id' => $customerId,
                            'branch_id' => $branch->id,
                            'product_sale_id' => $productSale->id,
                            'type' => 'credit',
                            'amount' => $paidAmount,
                            'transaction_date' => $productSale->sale_date,
                            'payment_method' => $productSale->payment_method,
                            'reference_no' => $productSale->reference_no,
                            'description' => 'Payment at product sale: '.$productSale->invoice_number,
                        ]);
                    }
                }

                return $productSale;
            });

            return response()->json([
                'status' => true,
                'message' => 'Product sale created successfully.',
                'data' => [
                    'product_sale' => $productSale->load(['branch:id,name,code', 'customer:id,name,type,phone', 'productItems.product:id,name']),
                    'due_amount' => round($productSale->total_amount - $productSale->paid_amount, 2),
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
                'message' => 'Unable to create product sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // One bill with branch details, for the receipt
    public function show($id): JsonResponse
    {
        try {
            $productSale = ProductSale::with(['branch:id,name,code,phone,address', 'customer', 'productItems.product:id,name'])->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Product sale retrieved successfully.',
                'data' => [
                    'product_sale' => $productSale,
                    'due_amount' => round($productSale->total_amount - $productSale->paid_amount, 2),
                    'customer_balance' => $productSale->customer_id ? $this->ledger->balance($productSale->customer_id) : null,
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product sale not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch product sale.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
