<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\CylinderReturn;
use App\Models\Expense;
use App\Models\GasSale;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Stock;
use App\Models\SupplierTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dashboard: money in and out for a period, what is owed, stock and recent activity.
 *   /api/dashboard?period=today|month|year&branch_id=4
 * No branch_id = all branches.
 */
class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'period' => 'nullable|in:today,month,year',
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        try {
            $period = $filters['period'] ?? 'month';
            $branchId = $filters['branch_id'] ?? null;
            [$from, $to] = $this->periodRange($period);

            // ---- Money for the period ----
            $cylinderSales = Sale::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('sale_date', [$from, $to]);
            $gasSales = GasSale::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('sale_date', [$from, $to]);
            $purchases = Purchase::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('purchase_date', [$from, $to]);
            $expenses = Expense::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('expense_date', [$from, $to]);

            $salesTotal = (float) (clone $cylinderSales)->sum('total_amount') + (float) (clone $gasSales)->sum('total_amount');
            $purchasesTotal = (float) (clone $purchases)->sum('total_amount');
            $expensesTotal = (float) (clone $expenses)->sum('amount');

            // Money actually received: customer payments (incl. payment at sale) + walk-in gas sales (always paid)
            $received = (float) CustomerTransaction::where('type', 'credit')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('transaction_date', [$from, $to])
                ->sum('amount')
                + (float) (clone $gasSales)->whereNull('customer_id')->sum('paid_amount');

            // ---- What is owed right now (not limited to the period) ----
            $receivable = (float) DB::table('customer_transactions')
                ->selectRaw("customer_id, SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END) AS bal")
                ->groupBy('customer_id')
                ->get()
                ->sum(fn ($row) => max(0, (float) $row->bal));
            $payable = (float) SupplierTransaction::selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) AS bal")
                ->value('bal');

            // ---- Stock now ----
            $stockRows = Stock::query()
                ->join('cylinder_sizes', 'cylinder_sizes.id', '=', 'stocks.cylinder_size_id')
                ->when($branchId, fn ($q) => $q->where('stocks.branch_id', $branchId))
                ->get(['stocks.filled_quantity', 'stocks.empty_quantity', 'cylinder_sizes.filled_value', 'cylinder_sizes.empty_value']);
            $filled = (int) $stockRows->sum('filled_quantity');
            $empty = (int) $stockRows->sum('empty_quantity');
            $stockValue = $stockRows->sum(fn ($s) => $s->filled_quantity * (float) $s->filled_value + $s->empty_quantity * (float) $s->empty_value);

            // Our cylinders with customers = issued to keep + empties not returned yet
            $pendingEmpties = max(0, (int) SaleItem::sum(DB::raw('quantity - empty_returned')) - (int) CylinderReturn::withoutGlobalScope('user_branch')->sum('quantity'));
            $issued = (int) Customer::sum('issued_cylinders');

            return response()->json([
                'status' => true,
                'message' => 'Dashboard retrieved successfully.',
                'data' => [
                    'period' => $period,
                    'from' => $from,
                    'to' => $to,
                    'totals' => [
                        'sales' => round($salesTotal, 2),
                        'cylinder_sales' => round((float) (clone $cylinderSales)->sum('total_amount'), 2),
                        'gas_sales' => round((float) (clone $gasSales)->sum('total_amount'), 2),
                        'sales_count' => (clone $cylinderSales)->count() + (clone $gasSales)->count(),
                        'purchases' => round($purchasesTotal, 2),
                        'purchases_count' => (clone $purchases)->count(),
                        'expenses' => round($expensesTotal, 2),
                        'expenses_count' => (clone $expenses)->count(),
                        // Simple result: sales - purchases - expenses (not an accounting profit)
                        'net' => round($salesTotal - $purchasesTotal - $expensesTotal, 2),
                        'received' => round($received, 2),
                    ],
                    'owed' => [
                        'receivable' => round($receivable, 2),  // customers owe us (receivable)
                        'payable' => round($payable, 2),        // we owe suppliers
                    ],
                    'stock' => [
                        'filled' => $filled,
                        'empty' => $empty,
                        'total' => $filled + $empty,
                        'value' => round($stockValue, 2),
                        'our_cylinders_out' => $issued + $pendingEmpties,
                        'pending_empties' => $pendingEmpties,
                        'issued_cylinders' => $issued,
                    ],
                    'counts' => [
                        'customers' => Customer::where('status', true)->count(),
                        'branches' => Branch::ofUserBranch()->where('status', true)->count(),
                        // Stock added by branch users that still needs a price from the admin (all dates)
                        'pending_price_gas' => Purchase::where('status', Purchase::STATUS_PENDING_PRICE)
                            ->where('purchase_type', Purchase::TYPE_REFILL)
                            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                            ->count(),
                        'pending_price_cylinder' => Purchase::where('status', Purchase::STATUS_PENDING_PRICE)
                            ->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)
                            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                            ->count(),
                    ],
                    'chart' => $this->chart($period, $from, $to, $branchId),
                    'recent' => $this->recent($branchId),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to load the dashboard.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** today = the last 7 days (sales have a date, not a time), month = this month, year = this year */
    private function periodRange(string $period): array
    {
        $now = now();

        return match ($period) {
            'today' => [$now->toDateString(), $now->toDateString()],
            'year' => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            default => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
        };
    }

    /**
     * Sales / purchases / expenses per bucket.
     * today -> last 7 days by day, month -> each day of the month, year -> each month.
     */
    private function chart(string $period, string $from, string $to, ?int $branchId): array
    {
        if ($period === 'today') {
            $from = now()->subDays(6)->toDateString();
        }

        $byMonth = $period === 'year';
        $keyOf = fn ($date) => $byMonth ? substr($date, 0, 7) : substr($date, 0, 10);

        // Empty buckets first, so days/months with no activity still show
        $buckets = [];
        $cursor = Carbon::parse($from);
        while ($cursor->toDateString() <= $to) {
            $key = $byMonth ? $cursor->format('Y-m') : $cursor->toDateString();
            $buckets[$key] = [
                'name' => $byMonth ? $cursor->format('M') : ($period === 'today' ? $cursor->format('D d') : $cursor->format('j')),
                'sales' => 0, 'purchases' => 0, 'expenses' => 0,
            ];
            $byMonth ? $cursor->addMonth() : $cursor->addDay();
        }

        $add = function (Collection $rows, string $dateField, string $amountField, string $series) use (&$buckets, $keyOf) {
            foreach ($rows as $row) {
                $key = $keyOf((string) $row->{$dateField});
                if (isset($buckets[$key])) {
                    $buckets[$key][$series] = round($buckets[$key][$series] + (float) $row->{$amountField}, 2);
                }
            }
        };

        $branch = fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q;
        $add($branch(Sale::query())->whereBetween('sale_date', [$from, $to])->get(['sale_date', 'total_amount']), 'sale_date', 'total_amount', 'sales');
        $add($branch(GasSale::query())->whereBetween('sale_date', [$from, $to])->get(['sale_date', 'total_amount']), 'sale_date', 'total_amount', 'sales');
        $add($branch(Purchase::query())->whereBetween('purchase_date', [$from, $to])->get(['purchase_date', 'total_amount']), 'purchase_date', 'total_amount', 'purchases');
        $add($branch(Expense::query())->whereBetween('expense_date', [$from, $to])->get(['expense_date', 'amount']), 'expense_date', 'amount', 'expenses');

        return array_values($buckets);
    }

    /** Latest 8 entries across cylinder sales, gas sales, purchases and expenses */
    private function recent(?int $branchId): array
    {
        $branch = fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q;

        $rows = collect()
            ->merge($branch(Sale::with('customer:id,name'))->latest('sale_date')->latest('id')->take(8)->get()
                ->map(fn ($s) => ['kind' => 'Sale', 'date' => $s->sale_date->toDateString(), 'ref' => $s->invoice_number,
                    'party' => $s->customer?->name, 'amount' => (float) $s->total_amount, 'created_at' => $s->created_at]))
            ->merge($branch(GasSale::with('customer:id,name'))->latest('sale_date')->latest('id')->take(8)->get()
                ->map(fn ($s) => ['kind' => 'Gas Sale', 'date' => Carbon::parse($s->sale_date)->toDateString(), 'ref' => $s->invoice_number,
                    'party' => $s->customer?->name ?? 'Walk-in', 'amount' => (float) $s->total_amount, 'created_at' => $s->created_at]))
            ->merge($branch(Purchase::with('supplier:id,name'))->latest('purchase_date')->latest('id')->take(8)->get()
                ->map(fn ($p) => ['kind' => 'Purchase', 'date' => Carbon::parse($p->purchase_date)->toDateString(), 'ref' => $p->invoice_number,
                    'party' => $p->supplier?->name, 'amount' => (float) $p->total_amount, 'created_at' => $p->created_at]))
            ->merge($branch(Expense::query())->latest('expense_date')->latest('id')->take(8)->get()
                ->map(fn ($e) => ['kind' => 'Expense', 'date' => $e->expense_date->toDateString(), 'ref' => $e->category,
                    'party' => $e->title, 'amount' => (float) $e->amount, 'created_at' => $e->created_at]));

        return $rows->sortByDesc(fn ($r) => $r['date'].' '.$r['created_at'])
            ->take(8)
            ->map(fn ($r) => collect($r)->except('created_at')->all())
            ->values()
            ->all();
    }
}
