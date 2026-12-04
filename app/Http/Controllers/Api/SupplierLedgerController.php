<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Services\SupplierLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Supplier statement (ledger): every purchase bill and payment with a running balance.
 * Balance = amount we still owe the supplier.
 */
class SupplierLedgerController extends Controller
{
    public function __construct(private SupplierLedgerService $ledger)
    {
    }

    /**
     * Optional date filter: /api/supplier-ledger/show/1?from=2026-11-01&to=2026-11-30
     */
    public function show(Request $request, $id): JsonResponse
    {
        // Outside try: invalid dates return Laravel's normal 422 response
        $filters = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $supplier = Supplier::findOrFail($id);

            // Balance before the "from" date (0 when no date filter)
            $openingBalance = ! empty($filters['from'])
                ? $this->ledger->balance($supplier->id, $filters['from'])
                : 0.0;

            $transactions = SupplierTransaction::with([
                    // Full ledger: show purchases from every branch
                    'purchase' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number', 'branch_id'),
                    'purchase.branch:id,name',
                ])
                ->where('supplier_id', $supplier->id)
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '<=', $date))
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get();

            // Running balance: debit adds (purchase bill), credit subtracts (we paid)
            $running = $openingBalance;
            $rows = $transactions->map(function ($t) use (&$running) {
                $amount = (float) $t->amount;
                $running = round($running + ($t->type === 'debit' ? $amount : -$amount), 2);

                return [
                    'id' => $t->id,
                    'date' => $t->transaction_date?->format('Y-m-d'),
                    'type' => $t->type,
                    'description' => $t->description,
                    'purchase_id' => $t->purchase_id,
                    'invoice_number' => $t->purchase?->invoice_number,
                    'branch' => $t->purchase?->branch?->name,
                    'payment_method' => $t->payment_method,
                    'reference_no' => $t->reference_no,
                    'debit' => $t->type === 'debit' ? $amount : null,
                    'credit' => $t->type === 'credit' ? $amount : null,
                    'balance' => $running,
                ];
            });

            return response()->json([
                'status' => true,
                'message' => 'Supplier ledger retrieved successfully.',
                'data' => [
                    'supplier' => $supplier,
                    'opening_balance' => $openingBalance,
                    'transactions' => $rows,
                    'summary' => [
                        'total_debit' => round($rows->sum('debit'), 2),
                        'total_credit' => round($rows->sum('credit'), 2),
                        'closing_balance' => $running,
                        'current_balance' => $this->ledger->balance($supplier->id),
                    ],
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch supplier ledger.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
