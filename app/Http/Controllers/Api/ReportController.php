<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CustomerTransaction;
use App\Models\Expense;
use App\Models\GasSale;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StaffPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Business report for a date range:
 *   /api/reports?from=2026-11-01&to=2026-11-30&branch_id=4
 * Default range = this month. No branch_id = all branches.
 */
class ReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        try {
            $from = $filters['from'] ?? now()->startOfMonth()->toDateString();
            $to = $filters['to'] ?? now()->endOfMonth()->toDateString();
            $branchId = $filters['branch_id'] ?? null;
            $branch = fn ($q, string $column = 'branch_id') => $branchId ? $q->where($column, $branchId) : $q;

            $sales = $branch(Sale::query())->whereBetween('sale_date', [$from, $to]);
            $gasSales = $branch(GasSale::query())->whereBetween('sale_date', [$from, $to]);
            $purchases = $branch(Purchase::query())->whereBetween('purchase_date', [$from, $to]);
            $expenses = $branch(Expense::query())->whereBetween('expense_date', [$from, $to]);

            $cylinderSalesTotal = (float) (clone $sales)->sum('total_amount');
            $gasSalesTotal = (float) (clone $gasSales)->sum('total_amount');
            $refillTotal = (float) (clone $purchases)->where('purchase_type', Purchase::TYPE_REFILL)->sum('total_amount');
            $newCylinderTotal = (float) (clone $purchases)->where('purchase_type', Purchase::TYPE_NEW_CYLINDER)->sum('total_amount');
            $salaries = StaffPayment::expenseBetween($from, $to, $branchId);
            $salaryTotal = (float) (clone $salaries)->sum(DB::raw('amount + advance_deducted'));
            $expensesTotal = (float) (clone $expenses)->sum('amount') + $salaryTotal;
            $salesTotal = $cylinderSalesTotal + $gasSalesTotal;
            $purchasesTotal = $refillTotal + $newCylinderTotal;

            // Money received in the range: customer payments + walk-in gas sales
            $received = (float) $branch(CustomerTransaction::where('type', 'credit'))
                ->whereBetween('transaction_date', [$from, $to])->sum('amount')
                + (float) (clone $gasSales)->whereNull('customer_id')->sum('paid_amount');

            // Cylinders sold per size (from cylinder sales in the range)
            $bySize = SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->join('cylinder_sizes', 'cylinder_sizes.id', '=', 'sale_items.cylinder_size_id')
                ->whereBetween('sales.sale_date', [$from, $to])
                ->when($branchId, fn ($q) => $q->where('sales.branch_id', $branchId))
                ->groupBy('cylinder_sizes.id', 'cylinder_sizes.name', 'cylinder_sizes.weight')
                ->selectRaw('cylinder_sizes.name, cylinder_sizes.weight,
                    SUM(sale_items.quantity) AS quantity,
                    SUM(CASE WHEN sale_items.sale_for = "shop" THEN sale_items.quantity ELSE 0 END) AS shop_quantity,
                    SUM(sale_items.total_price) AS amount')
                ->orderByDesc('quantity')
                ->get()
                ->map(fn ($r) => [
                    'cylinder_size' => $r->name,
                    'weight' => (float) $r->weight,
                    'quantity' => (int) $r->quantity,
                    'home_quantity' => (int) $r->quantity - (int) $r->shop_quantity,
                    'shop_quantity' => (int) $r->shop_quantity,
                    'amount' => round((float) $r->amount, 2),
                ]);

            // Expenses per category
            $byCategory = (clone $expenses)
                ->selectRaw('category, COUNT(*) AS entries, SUM(amount) AS amount')
                ->groupBy('category')
                ->orderByDesc('amount')
                ->get()
                ->map(fn ($r) => ['category' => $r->category, 'entries' => (int) $r->entries, 'amount' => round((float) $r->amount, 2)]);

            // Payroll salaries are one more line of the categories
            if ($salaryTotal > 0) {
                $byCategory = $byCategory
                    ->push(['category' => 'Staff Salary (Payroll)', 'entries' => (clone $salaries)->count(), 'amount' => round($salaryTotal, 2)])
                    ->sortByDesc('amount')
                    ->values();
            }

            // Top 10 customers by sales (cylinder + gas) in the range
            $topCustomers = DB::query()
                ->fromSub(
                    (clone $sales)->select('customer_id', 'total_amount')
                        ->unionAll((clone $gasSales)->whereNotNull('customer_id')->select('customer_id', 'total_amount')),
                    'all_sales'
                )
                ->join('customers', 'customers.id', '=', 'all_sales.customer_id')
                ->groupBy('customers.id', 'customers.name', 'customers.phone')
                ->selectRaw('customers.name, customers.phone, COUNT(*) AS bills, SUM(all_sales.total_amount) AS amount')
                ->orderByDesc('amount')
                ->limit(10)
                ->get()
                ->map(fn ($r) => ['name' => $r->name, 'phone' => $r->phone, 'bills' => (int) $r->bills, 'amount' => round((float) $r->amount, 2)]);

            // Per branch (only when no branch filter)
            $byBranch = $branchId ? [] : Branch::orderBy('name')->get(['id', 'name'])->map(function ($b) use ($from, $to) {
                $sales = (float) Sale::where('branch_id', $b->id)->whereBetween('sale_date', [$from, $to])->sum('total_amount')
                    + (float) GasSale::where('branch_id', $b->id)->whereBetween('sale_date', [$from, $to])->sum('total_amount');
                $purchases = (float) Purchase::where('branch_id', $b->id)->whereBetween('purchase_date', [$from, $to])->sum('total_amount');
                $expenses = (float) Expense::where('branch_id', $b->id)->whereBetween('expense_date', [$from, $to])->sum('amount')
                    + (float) StaffPayment::expenseBetween($from, $to, $b->id)->sum(DB::raw('amount + advance_deducted'));

                return [
                    'branch' => $b->name,
                    'sales' => round($sales, 2),
                    'purchases' => round($purchases, 2),
                    'expenses' => round($expenses, 2),
                    'net' => round($sales - $purchases - $expenses, 2),
                ];
            })->values();

            return response()->json([
                'status' => true,
                'message' => 'Report retrieved successfully.',
                'data' => [
                    'from' => $from,
                    'to' => $to,
                    'summary' => [
                        'sales' => round($salesTotal, 2),
                        'cylinder_sales' => round($cylinderSalesTotal, 2),
                        'cylinder_sales_count' => (clone $sales)->count(),
                        'gas_sales' => round($gasSalesTotal, 2),
                        'gas_sales_count' => (clone $gasSales)->count(),
                        'gas_kg' => round((float) (clone $gasSales)->sum('quantity_kg'), 3),
                        // Already taken off the sales above
                        'discounts' => round((float) (clone $sales)->sum('discount') + (float) (clone $gasSales)->sum('discount'), 2),
                        'purchases' => round($purchasesTotal, 2),
                        'refill_purchases' => round($refillTotal, 2),
                        'new_cylinder_purchases' => round($newCylinderTotal, 2),
                        'expenses' => round($expensesTotal, 2),
                        'gross' => round($salesTotal - $purchasesTotal, 2),                 // sales - purchases
                        'net' => round($salesTotal - $purchasesTotal - $expensesTotal, 2),  // sales - purchases - expenses
                        'received' => round($received, 2),
                    ],
                    'monthly' => $this->monthly($from, $to, $branchId),
                    'by_size' => $bySize,
                    'by_category' => $byCategory,
                    'top_customers' => $topCustomers,
                    'by_branch' => $byBranch,
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to build the report.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Sales, purchases and expenses per month inside the range */
    private function monthly(string $from, string $to, ?int $branchId): array
    {
        $months = [];
        $cursor = Carbon::parse($from)->startOfMonth();
        $end = Carbon::parse($to)->startOfMonth();
        while ($cursor <= $end) {
            $months[$cursor->format('Y-m')] = ['month' => $cursor->format('M Y'), 'sales' => 0, 'purchases' => 0, 'expenses' => 0];
            $cursor->addMonth();
        }

        $sum = function ($query, string $dateColumn, string $amountColumn, string $series) use (&$months, $from, $to, $branchId) {
            $query->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween($dateColumn, [$from, $to])
                ->selectRaw("DATE_FORMAT($dateColumn, '%Y-%m') AS ym, SUM($amountColumn) AS total")
                ->groupBy('ym')
                ->get()
                ->each(function ($row) use (&$months, $series) {
                    if (isset($months[$row->ym])) {
                        $months[$row->ym][$series] = round($months[$row->ym][$series] + (float) $row->total, 2);
                    }
                });
        };

        $sum(Sale::query(), 'sale_date', 'total_amount', 'sales');
        $sum(GasSale::query(), 'sale_date', 'total_amount', 'sales');
        $sum(Purchase::query(), 'purchase_date', 'total_amount', 'purchases');
        $sum(Expense::query(), 'expense_date', 'amount', 'expenses');
        $sum(StaffPayment::where('type', StaffPayment::SALARY), 'payment_date', 'amount + advance_deducted', 'expenses');

        return array_values($months);
    }
}
