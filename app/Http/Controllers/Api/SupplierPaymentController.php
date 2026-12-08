<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierPayment\StoreSupplierPaymentRequest;
use App\Http\Requests\SupplierPayment\UpdateSupplierPaymentRequest;
use App\Models\SupplierTransaction;
use App\Services\SupplierLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Payments made to suppliers (credit rows in supplier_transactions).
 * - Separate payment: purchase_id is null, managed here.
 * - Payment at purchase: purchase_id is set, listed here but changed from the purchase.
 */
class SupplierPaymentController extends Controller
{
    public function __construct(private SupplierLedgerService $ledger)
    {
    }

    /**
     * Optional filters: supplier_id, from, to, payment_method
     * Example: /api/supplier-payments?supplier_id=1&from=2026-11-01&to=2026-11-30
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'payment_method' => ['nullable', Rule::in(SupplierTransaction::PAYMENT_METHODS)],
        ]);

        try {
            $payments = SupplierTransaction::with(['supplier:id,name', 'purchase:id,invoice_number'])
                ->where('type', 'credit')
                ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('supplier_id', $id))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '<=', $date))
                ->when($filters['payment_method'] ?? null, fn ($q, $method) => $q->where('payment_method', $method))
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Supplier payments retrieved successfully.',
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

    public function store(StoreSupplierPaymentRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $payment = DB::transaction(function () use ($validated) {

                // Lock the supplier so two payments at the same time cannot both pass the balance check
                $this->ledger->lockSupplier($validated['supplier_id']);

                $payment = SupplierTransaction::create([
                    'supplier_id' => $validated['supplier_id'],
                    'purchase_id' => null,
                    'branch_id' => $validated['branch_id'] ?? null,
                    'type' => 'credit',
                    'amount' => $validated['amount'],
                    'transaction_date' => $validated['payment_date'],
                    'payment_method' => $validated['payment_method'],
                    'reference_no' => $validated['reference_no'] ?? null,
                    'description' => $validated['description'] ?? 'Supplier payment',
                ]);

                // No advance: throws ValidationException if payment is more than the outstanding balance
                $this->ledger->ensureNotNegative($validated['supplier_id']);

                return $payment;
            });

            return response()->json([
                'status' => true,
                'message' => 'Supplier payment recorded successfully.',
                'data' => [
                    'payment' => $payment->load('supplier:id,name'),
                    'supplier_balance' => $this->ledger->balance($payment->supplier_id),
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
            $payment = SupplierTransaction::with(['supplier:id,name', 'purchase:id,invoice_number'])
                ->where('type', 'credit')
                ->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Supplier payment retrieved successfully.',
                'data' => [
                    'payment' => $payment,
                    'supplier_balance' => $this->ledger->balance($payment->supplier_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier payment not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateSupplierPaymentRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();

            // where('type', 'credit'): a purchase bill (debit) id returns 404, never treated as a payment
            $payment = SupplierTransaction::with('purchase:id,invoice_number')
                ->where('type', 'credit')
                ->findOrFail($id);

            // Payment made with a purchase must be changed from the purchase (paid_amount)
            if ($payment->purchase_id) {
                return response()->json([
                    'status' => false,
                    'message' => 'This payment was made with purchase invoice '.$payment->purchase->invoice_number
                        .'. Change it by editing that purchase.',
                ], 422);
            }

            DB::transaction(function () use ($validated, $payment) {

                $this->ledger->lockSupplier($payment->supplier_id);

                $payment->fill([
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

                if (array_key_exists('branch_id', $validated)) {
                    $payment->branch_id = $validated['branch_id'];
                }

                $payment->save();

                // Increasing the amount must not create an advance
                $this->ledger->ensureNotNegative($payment->supplier_id);
            });

            return response()->json([
                'status' => true,
                'message' => 'Supplier payment updated successfully.',
                'data' => [
                    'payment' => $payment->load('supplier:id,name'),
                    'supplier_balance' => $this->ledger->balance($payment->supplier_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier payment not found.',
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
            $payment = SupplierTransaction::with('purchase:id,invoice_number')
                ->where('type', 'credit')
                ->findOrFail($id);

            if ($payment->purchase_id) {
                return response()->json([
                    'status' => false,
                    'message' => 'This payment was made with purchase invoice '.$payment->purchase->invoice_number
                        .'. Change it by editing that purchase.',
                ], 422);
            }

            // Deleting a payment only increases what we owe, so no balance check is needed
            $payment->delete();

            return response()->json([
                'status' => true,
                'message' => 'Supplier payment deleted successfully.',
                'data' => [
                    'supplier_balance' => $this->ledger->balance($payment->supplier_id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier payment not found.',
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
