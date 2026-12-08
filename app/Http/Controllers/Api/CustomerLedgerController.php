<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Services\CustomerLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Customer statement (ledger): every bill and payment with a running balance,
 * plus empty cylinders still pending.
 */
class CustomerLedgerController extends Controller
{
    public function __construct(private CustomerLedgerService $ledger)
    {
    }

    /**
     * Optional date filter: /api/customer-ledger/show/1?from=2026-11-01&to=2026-11-30
     */
    public function show(Request $request, $id): JsonResponse
    {
        // Outside try: invalid dates return Laravel's normal 422 response
        $filters = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $customer = Customer::findOrFail($id);

            // Balance before the "from" date (0 when no date filter)
            $openingBalance = ! empty($filters['from'])
                ? $this->ledger->balance($customer->id, $filters['from'])
                : 0.0;

            $transactions = CustomerTransaction::with([
                    'branch:id,name,code',
                    // Full ledger: show invoice numbers from every branch
                    'sale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
                    'gasSale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
                    'productSale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
                ])
                ->where('customer_id', $customer->id)
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '<=', $date))
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get();

            // Running balance: debit adds (customer owes more), credit subtracts (customer paid)
            $running = $openingBalance;
            $rows = $transactions->map(function ($t) use (&$running) {
                $running = round($running + ($t->type === 'debit' ? $t->amount : -$t->amount), 2);

                return [
                    'id' => $t->id,
                    'date' => $t->transaction_date?->format('Y-m-d'),
                    'type' => $t->type,
                    'description' => $t->description,
                    'invoice_number' => $t->sale?->invoice_number ?? $t->gasSale?->invoice_number ?? $t->productSale?->invoice_number,
                    // Which bill this row belongs to, so the ledger can print it (null for a plain payment)
                    'bill_type' => $t->sale_id ? 'cylinder' : ($t->gas_sale_id ? 'gas' : ($t->product_sale_id ? 'product' : null)),
                    'bill_id' => $t->sale_id ?? $t->gas_sale_id ?? $t->product_sale_id,
                    'branch' => $t->branch?->name,
                    'payment_method' => $t->payment_method,
                    'reference_no' => $t->reference_no,
                    'debit' => $t->type === 'debit' ? $t->amount : null,
                    'credit' => $t->type === 'credit' ? $t->amount : null,
                    'balance' => $running,
                ];
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer ledger retrieved successfully.',
                'data' => [
                    'customer' => $customer,
                    'opening_balance' => $openingBalance,
                    'transactions' => $rows,
                    'summary' => [
                        'total_debit' => round($transactions->where('type', 'debit')->sum('amount'), 2),
                        'total_credit' => round($transactions->where('type', 'credit')->sum('amount'), 2),
                        'closing_balance' => $running,
                        'current_balance' => $this->ledger->balance($customer->id),
                    ],
                    'pending_cylinders' => $this->ledger->pendingCylinders($customer->id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch customer ledger.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
