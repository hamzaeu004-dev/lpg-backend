<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\MilkEntry;
use App\Models\MilkParty;
use App\Models\MilkPayment;
use Illuminate\Validation\ValidationException;

/**
 * Milk stock and ledger calculations.
 *
 * Stock   = purchase - sale - waste (per branch and milk type)
 * Balance = opening balance + bills - payments. Customer: they owe us. Supplier: we owe them.
 */
class MilkService
{
    /** Kg in hand: ['cow' => 12.5, 'buffalo' => 0]. No branch = all branches the user can see. */
    public function stock(?int $branchId = null): array
    {
        $rows = MilkEntry::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('milk_type')
            ->selectRaw("milk_type, SUM(CASE WHEN kind = 'purchase' THEN quantity_kg ELSE -quantity_kg END) AS kg")
            ->pluck('kg', 'milk_type');

        return collect(MilkEntry::TYPES)->mapWithKeys(fn ($t) => [$t => round((float) ($rows[$t] ?? 0), 3)])->all();
    }

    /** Must be the first query inside DB::transaction, so two requests cannot use the same milk or the same balance */
    public function lockBranch(int $branchId): void
    {
        Branch::lockForUpdate()->findOrFail($branchId);
    }

    /** Call after the change: more milk cannot go out than came in */
    public function ensureStock(int $branchId): void
    {
        foreach ($this->stock($branchId) as $type => $kg) {
            if ($kg < 0) {
                throw ValidationException::withMessages([
                    'quantity_kg' => 'Not enough '.$type.' milk in stock: '.abs($kg).' kg short.',
                ]);
            }
        }
    }

    /** $beforeDate: balance before that date (ledger opening) */
    public function balance(MilkParty $party, ?string $beforeDate = null): float
    {
        $bills = MilkEntry::where('milk_party_id', $party->id)
            ->when($beforeDate, fn ($q) => $q->where('entry_date', '<', $beforeDate))->sum('total_amount');
        $paid = MilkPayment::where('milk_party_id', $party->id)
            ->when($beforeDate, fn ($q) => $q->where('payment_date', '<', $beforeDate))->sum('amount');

        return round((float) $party->opening_balance + (float) $bills - (float) $paid, 2);
    }

    /** Call after the change: no advance, same rule as the gas ledgers */
    public function ensureNoAdvance(MilkParty $party, string $field = 'amount'): void
    {
        $balance = $this->balance($party);

        if ($balance < 0) {
            throw ValidationException::withMessages([
                $field => 'Not allowed: payments of '.$party->name.' would be Rs '.number_format(abs($balance), 2).' more than the bills.',
            ]);
        }
    }
}
