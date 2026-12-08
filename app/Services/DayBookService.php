<?php

namespace App\Services;

use App\Models\CustomerTransaction;
use App\Models\DayBook;
use App\Models\Expense;
use App\Models\GasSale;
use App\Models\MilkEntry;
use App\Models\MilkPayment;
use App\Models\ProductSale;
use App\Models\Sale;
use App\Models\SupplierTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds a branch's Day Book for one date from the records already saved:
 *   In    : customer payments (incl. paid with a sale), walk-in gas / product sales
 *   Out   : supplier payments, expenses
 *   Credit: the unpaid part of each sale bill of the day - shown, never counted as cash
 * Only cash counts in the drawer; bank / wallet payments are shown apart.
 */
class DayBookService
{
    /** Every money entry of the day, oldest first */
    public function entries(int $branchId, string $date): Collection
    {
        $rows = collect();

        // Customer payments (paid with a sale or on their own). Opening balance rows are not money.
        CustomerTransaction::with([
                'customer:id,name',
                'sale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
                'gasSale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
                'productSale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
            ])
            ->where('branch_id', $branchId)
            ->where('type', 'credit')
            ->where('is_opening', false)
            ->whereDate('transaction_date', $date)
            ->get()
            ->each(function ($t) use ($rows) {
                $invoice = $t->sale?->invoice_number ?? $t->gasSale?->invoice_number ?? $t->productSale?->invoice_number;
                $rows->push($this->row('in', $invoice ? 'Sale payment' : 'Customer payment', $invoice,
                    $t->customer?->name, $t->payment_method, $t->amount, $t->created_at));
            });

        // Walk-in sales are paid in full and have no ledger row
        GasSale::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)->whereNull('customer_id')
            ->whereDate('sale_date', $date)->where('paid_amount', '>', 0)
            ->get()
            ->each(fn ($s) => $rows->push($this->row('in', 'Gas sale', $s->invoice_number, 'Walk-in',
                $s->payment_method, $s->paid_amount, $s->created_at)));

        ProductSale::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)->whereNull('customer_id')
            ->whereDate('sale_date', $date)->where('paid_amount', '>', 0)
            ->get()
            ->each(fn ($s) => $rows->push($this->row('in', 'Product sale', $s->invoice_number, 'Walk-in',
                $s->payment_method, $s->paid_amount, $s->created_at)));

        // Sales on credit: unpaid part of each customer bill of the day
        $this->creditSales($branchId, $date)->each(fn ($r) => $rows->push($r));

        // Supplier payments made from this branch (with a purchase or on their own)
        SupplierTransaction::with([
                'supplier:id,name',
                'purchase' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'invoice_number'),
            ])
            ->where('branch_id', $branchId)
            ->where('type', 'credit')
            ->whereDate('transaction_date', $date)
            ->get()
            ->each(fn ($t) => $rows->push($this->row('out', 'Supplier payment', $t->purchase?->invoice_number,
                $t->supplier?->name, $t->payment_method, $t->amount, $t->created_at)));

        Expense::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->where('status', true)
            ->whereDate('expense_date', $date)
            ->get()
            ->each(fn ($e) => $rows->push($this->row('out', 'Expense', $e->category, $e->title,
                $e->payment_method, $e->amount, $e->created_at)));

        // Milk money goes in the same drawer
        MilkPayment::withoutGlobalScope('user_branch')
            ->with([
                'party' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'name'),
                'entry' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'kind'),
            ])
            ->where('branch_id', $branchId)
            ->whereDate('payment_date', $date)
            ->get()
            ->each(fn ($p) => $rows->push($this->row($p->direction,
                $p->direction === 'out' ? 'Milk supplier payment' : ($p->entry ? 'Milk sale' : 'Milk customer payment'),
                $p->entry?->ref, $p->party?->name ?? 'Walk-in', $p->payment_method, $p->amount, $p->created_at)));

        return $rows->sortBy('time')->values();
    }

    /**
     * Totals of the day. Opening cash = cash kept in the branch by the last day book before this date.
     */
    public function summary(int $branchId, string $date, ?Collection $entries = null): array
    {
        $entries ??= $this->entries($branchId, $date);

        $sum = fn ($direction, $cash) => round($entries
            ->where('direction', $direction)
            ->filter(fn ($r) => ($r['method'] === 'cash') === $cash)
            ->sum('amount'), 2);

        $opening = (float) (DayBook::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->whereDate('book_date', '<', $date)
            ->orderByDesc('book_date')
            ->value('kept_cash') ?? 0);

        $cashIn = $sum('in', true);
        $cashOut = $sum('out', true);

        return [
            'opening_cash' => round($opening, 2),
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'expected_cash' => round($opening + $cashIn - $cashOut, 2),
            'other_in' => $sum('in', false),
            'other_out' => $sum('out', false),
            'credit_sales' => round($entries->where('direction', 'credit')->sum('amount'), 2),
        ];
    }

    /**
     * Customer bills of the day with something still unpaid. Paid = payments linked to that bill.
     */
    private function creditSales(int $branchId, string $date): Collection
    {
        $rows = collect();

        $bills = [
            ['Cylinder sale', Sale::class, 'sale_id'],
            ['Gas sale', GasSale::class, 'gas_sale_id'],
            ['Product sale', ProductSale::class, 'product_sale_id'],
        ];

        foreach ($bills as [$kind, $model, $column]) {
            $list = $model::withoutGlobalScope('user_branch')
                ->with('customer:id,name')
                ->where('branch_id', $branchId)
                ->whereNotNull('customer_id')
                ->whereDate('sale_date', $date)
                ->get();

            if ($list->isEmpty()) {
                continue;
            }

            $paid = CustomerTransaction::whereIn($column, $list->pluck('id'))
                ->where('type', 'credit')
                ->selectRaw("$column as bill_id, sum(amount) as paid")
                ->groupBy($column)
                ->pluck('paid', 'bill_id');

            foreach ($list as $bill) {
                $due = round((float) $bill->total_amount - (float) ($paid[$bill->id] ?? 0), 2);
                if ($due > 0) {
                    $rows->push($this->row('credit', $kind, $bill->invoice_number, $bill->customer?->name,
                        'credit', $due, $bill->created_at));
                }
            }
        }

        // Milk taken on a monthly account
        MilkEntry::withoutGlobalScope('user_branch')
            ->with([
                'party' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'name'),
                'payment' => fn ($q) => $q->withoutGlobalScope('user_branch'),
            ])
            ->where('branch_id', $branchId)
            ->where('kind', 'sale')
            ->whereNotNull('milk_party_id')
            ->whereDate('entry_date', $date)
            ->get()
            ->each(function ($e) use ($rows) {
                $due = round((float) $e->total_amount - (float) $e->payment?->amount, 2);
                if ($due > 0) {
                    $rows->push($this->row('credit', 'Milk sale', $e->ref, $e->party?->name, 'credit', $due, $e->created_at));
                }
            });

        return $rows;
    }

    /**
     * Earlier days (last 7) that have money entries but no sent / approved day book yet.
     */
    public function unclosedDays(int $branchId, string $date): array
    {
        $from = Carbon::parse($date)->subDays(7)->toDateString();
        $to = Carbon::parse($date)->subDay()->toDateString();

        $dates = collect()
            ->merge(CustomerTransaction::where('branch_id', $branchId)->where('type', 'credit')->where('is_opening', false)
                ->whereBetween('transaction_date', [$from, $to])->pluck('transaction_date'))
            ->merge(Sale::withoutGlobalScope('user_branch')->where('branch_id', $branchId)->whereBetween('sale_date', [$from, $to])->pluck('sale_date'))
            ->merge(GasSale::withoutGlobalScope('user_branch')->where('branch_id', $branchId)->whereBetween('sale_date', [$from, $to])->pluck('sale_date'))
            ->merge(ProductSale::withoutGlobalScope('user_branch')->where('branch_id', $branchId)->whereBetween('sale_date', [$from, $to])->pluck('sale_date'))
            ->merge(SupplierTransaction::where('branch_id', $branchId)->where('type', 'credit')->whereBetween('transaction_date', [$from, $to])->pluck('transaction_date'))
            ->merge(Expense::withoutGlobalScope('user_branch')->where('branch_id', $branchId)->whereBetween('expense_date', [$from, $to])->pluck('expense_date'))
            ->merge(MilkPayment::withoutGlobalScope('user_branch')->where('branch_id', $branchId)->whereBetween('payment_date', [$from, $to])->pluck('payment_date'))
            ->merge(MilkEntry::withoutGlobalScope('user_branch')->where('branch_id', $branchId)->where('kind', 'sale')->whereBetween('entry_date', [$from, $to])->pluck('entry_date'))
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique();

        $closed = DayBook::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->whereBetween('book_date', [$from, $to])
            ->whereIn('status', [DayBook::STATUS_SENT, DayBook::STATUS_APPROVED])
            ->pluck('book_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString());

        return $dates->diff($closed)->sort()->values()->all();
    }

    private function row(string $direction, string $kind, ?string $ref, ?string $party, ?string $method, $amount, $createdAt): array
    {
        return [
            'direction' => $direction,           // in | out | credit (not cash)
            'kind' => $kind,
            'ref' => $ref,
            'party' => $party,
            'method' => $method ?: 'cash',
            'amount' => round((float) $amount, 2),
            'time' => $createdAt?->toIso8601String(), // shown in local time by the app
        ];
    }
}
