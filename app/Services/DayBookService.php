<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashEntry;
use App\Models\VehicleExpense;
use App\Models\VehicleReceipt;
use App\Models\StaffPayment;
use App\Models\CustomerTransaction;
use App\Models\DayBook;
use App\Models\Expense;
use App\Models\GasSale;
use App\Models\MilkEntry;
use App\Models\MilkPayment;
use App\Models\ProductSale;
use App\Models\Sale;
use App\Models\SupplierTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds a branch's Day Book for one date from the records already saved:
 *   In    : customer payments (incl. paid with a sale), walk-in gas / product sales,
 *           main branch only: cash handed over by the branches (approved day books)
 *   Out   : supplier payments, expenses
 *   Both  : Cash In / Out entries (people, home, bank, branch to branch)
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
            ->each(fn ($s) => $rows->push($this->row('in', 'Parchun sale', $s->invoice_number, 'Walk-in',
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

        // Vehicles: money received for their jobs and money spent on them
        VehicleReceipt::with('income.vehicle')
            ->where('branch_id', $branchId)
            ->whereDate('payment_date', $date)
            ->get()
            ->each(fn ($r) => $rows->push($this->row('in', 'Vehicle earning', $r->income->vehicle->plate_number,
                $r->income->party_name, $r->payment_method, $r->amount, $r->created_at)));

        VehicleExpense::with('vehicle')
            ->where('branch_id', $branchId)
            ->whereDate('expense_date', $date)
            ->get()
            ->each(fn ($e) => $rows->push($this->row('out', 'Vehicle expense', $e->vehicle->plate_number,
                $e->title ?: ucfirst($e->kind), $e->payment_method, $e->amount, $e->created_at)));

        // Payroll: advances and salaries paid from this branch
        StaffPayment::with('staff:id,name')
            ->where('branch_id', $branchId)
            ->where('amount', '>', 0)
            ->whereDate('payment_date', $date)
            ->get()
            ->each(fn ($p) => $rows->push($this->row('out', $p->type === StaffPayment::ADVANCE ? 'Staff advance' : 'Staff salary', null,
                $p->staff->name, $p->payment_method, $p->amount, $p->created_at)));

        // Cash In / Out. A transfer is Out for the branch that gives and In for the one that gets.
        CashEntry::touchingBranch($branchId)
            ->with(['branch:id,name', 'toBranch:id,name'])
            ->whereDate('entry_date', $date)
            ->get()
            ->each(function ($e) use ($rows, $branchId) {
                if ($e->kind === CashEntry::KIND_TRANSFER) {
                    $gives = (int) $e->branch_id === $branchId;
                    $direction = $gives ? 'out' : 'in';
                    $kind = $gives ? 'Cash to branch' : 'Cash from branch';
                    $party = $gives ? $e->toBranch?->name : $e->branch?->name;
                } else {
                    $direction = $e->kind;
                    $kind = $e->kind === CashEntry::KIND_IN ? 'Cash received' : 'Cash given';
                    $party = $e->person_name ?? ucfirst($e->party);
                }

                $rows->push($this->row($direction, $kind, $e->note ? Str::limit($e->note, 40) : null, $party,
                    'cash', $e->amount, $e->created_at));
            });

        // Main branch: cash the branches handed over, counted when their day book was approved
        $this->receivedFromBranches($branchId)
            ->with('branch:id,name')
            ->whereDate('received_on', $date)
            ->get()
            ->each(fn ($b) => $rows->push($this->row('in', 'Received from branch', 'Day '.$b->book_date->format('d M'),
                $b->branch?->name, 'cash', $b->handed_over, $b->reviewed_at)));

        return $rows->sortBy('time')->values();
    }

    /** Approved day books whose handed over cash came to this branch (nothing unless it is the main branch) */
    private function receivedFromBranches(int $branchId): Builder
    {
        return DayBook::withoutGlobalScope('user_branch')
            ->where('status', DayBook::STATUS_APPROVED)
            ->whereNotNull('received_on')
            ->where('branch_id', '!=', $branchId)
            ->when($branchId !== Branch::mainId(), fn ($q) => $q->whereRaw('1 = 0'));
    }

    /** Is this day already sent / closed (its entries are locked)? */
    public function isClosed(int $branchId, string $date): bool
    {
        return DayBook::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->whereDate('book_date', $date)
            ->whereIn('status', [DayBook::STATUS_SENT, DayBook::STATUS_APPROVED])
            ->exists();
    }

    /** First day from $date that is still open: cash received after closing belongs to the next day */
    public function nextOpenDay(int $branchId, string $date): string
    {
        while ($this->isClosed($branchId, $date)) {
            $date = Carbon::parse($date)->addDay()->toDateString();
        }

        return $date;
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
            ['Parchun sale', GasSale::class, 'gas_sale_id'],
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
            ->merge(VehicleReceipt::where('branch_id', $branchId)->whereBetween('payment_date', [$from, $to])->pluck('payment_date'))
            ->merge(VehicleExpense::where('branch_id', $branchId)->whereBetween('expense_date', [$from, $to])->pluck('expense_date'))
            ->merge(StaffPayment::where('branch_id', $branchId)->where('amount', '>', 0)->whereBetween('payment_date', [$from, $to])->pluck('payment_date'))
            ->merge(CashEntry::touchingBranch($branchId)->whereBetween('entry_date', [$from, $to])->pluck('entry_date'))
            ->merge($this->receivedFromBranches($branchId)->whereBetween('received_on', [$from, $to])->pluck('received_on'))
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
