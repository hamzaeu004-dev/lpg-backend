<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerPayment\StoreCustomerPaymentRequest;
use App\Http\Requests\CustomerPayment\UpdateCustomerPaymentRequest;
use App\Models\CustomerTransaction;
use App\Services\CustomerLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Payments received from customers (credit rows in customer_transactions) — collecting customer dues.
 * - Separate payment: sale_id and gas_sale_id are null, managed here.
 * - Payment at sale: linked to a sale / gas sale, listed here but changed from that sale.
 */
class CustomerPaymentController extends Controller
{
    public function __construct(private CustomerLedgerService $ledger)
    {
    }

    /**
     * Optional filters: customer_id, branch_id, from, to, payment_method
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'branch_id' => 'nullable|exists:branches,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'payment_method' => ['nullable', Rule::in(CustomerTransaction::PAYMENT_METHODS)],
        ]);

        try {
            $payments = CustomerTransaction::ofUserBranch()->with([
                    'customer:id,name,type,phone',
                    'branch:id,name,code',
                    'sale:id,invoice_number',
                    'gasSale:id,invoice_number',
                ])
                ->where('type', 'credit')
                ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '<=', $date))
                ->when($filters['payment_method'] ?? null, fn ($q, $method) => $q->where('payment_method', $method))
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Customer payments retrieved successfully.',
                'data' => [
                    'payments' => $payments,
                    'total_amount' => round($payments->sum('amount'), 2),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch payments.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreCustomerPaymentRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $payment = DB::transaction(function () use ($validated) {

                // Lock the customer so two payments at the same time cannot both pass the balance check
                $this->ledger->lockCustomer($validated['customer_id']);

                $payment = CustomerTransaction::create([
                    'customer_id' => $validated['customer_id'],
                    'branch_id' => $validated['branch_id'],
                    'type' => 'credit',
                    'amount' => $validated['amount'],
                    'transaction_date' => $validated['payment_date'],
                    'payment_method' => $validated['payment_method'],
                    'reference_no' => $validated['reference_no'] ?? null,
                    'description' => $validated['description'] ?? 'Customer payment',
                ]);

                // No advance: payment cannot be more than the outstanding balance
                $this->ledger->ensureNotNegative($validated['customer_id']);

                return $payment;
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer payment recorded successfully.',
                'data' => [
                    'payment' => $payment->load(['customer:id,name,type,phone', 'branch:id,name,code']),
                    'customer_balance' => $this->ledger->balance($payment->customer_id),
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
                'message' => 'Unable to record payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $payment = CustomerTransaction::ofUserBranch()->with([
                    'customer:id,name,type,phone',
                    'branch:id,name,code',
                    'sale:id,invoice_number',
                    'gasSale:id,invoice_number',
                ])
                ->where('type', 'credit')
                ->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Customer payment retrieved successfully.',
                'data' => [
                    'payment' => $payment,
                    'customer_balance' => $this->ledger->balance($payment->customer_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer payment not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateCustomerPaymentRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();

            // where('type', 'credit'): a sale bill (debit) id returns 404, never treated as a payment
            $payment = CustomerTransaction::ofUserBranch()->where('type', 'credit')->findOrFail($id);

            // Payment made with a sale must be changed from that sale (paid_amount)
            if ($payment->sale_id || $payment->gas_sale_id || $payment->product_sale_id) {
                return response()->json([
                    'status' => false,
                    'message' => 'This payment was taken with a sale. Change it by editing that sale.',
                ], 422);
            }

            DB::transaction(function () use ($validated, $payment) {

                $this->ledger->lockCustomer($payment->customer_id);

                $payment->fill([
                    'branch_id' => $validated['branch_id'] ?? $payment->branch_id,
                    'amount' => $validated['amount'] ?? $payment->amount,
                    'transaction_date' => $validated['payment_date'] ?? $payment->transaction_date,
                    'payment_method' => $validated['payment_method'] ?? $payment->payment_method,
                ]);

                if (array_key_exists('reference_no', $validated)) {
                    $payment->reference_no = $validated['reference_no'];
                }

                if (array_key_exists('description', $validated)) {
                    $payment->description = $validated['description'];
                }

                $payment->save();

                // Increasing the amount must not create an advance
                $this->ledger->ensureNotNegative($payment->customer_id);
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer payment updated successfully.',
                'data' => [
                    'payment' => $payment->load(['customer:id,name,type,phone', 'branch:id,name,code']),
                    'customer_balance' => $this->ledger->balance($payment->customer_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer payment not found.',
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
                'message' => 'Unable to update payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $payment = CustomerTransaction::ofUserBranch()->where('type', 'credit')->findOrFail($id);

            if ($payment->sale_id || $payment->gas_sale_id || $payment->product_sale_id) {
                return response()->json([
                    'status' => false,
                    'message' => 'This payment was taken with a sale. Change it by editing that sale.',
                ], 422);
            }

            // Deleting a payment only increases what the customer owes, so no balance check is needed
            $payment->delete();

            return response()->json([
                'status' => true,
                'message' => 'Customer payment deleted successfully.',
                'data' => [
                    'customer_balance' => $this->ledger->balance($payment->customer_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer payment not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
