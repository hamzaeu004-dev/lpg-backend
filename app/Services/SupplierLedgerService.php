<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierTransaction;
use Illuminate\Validation\ValidationException;

/**
 * Supplier ledger (account) calculations.
 *
 * Balance = total debit (purchase bills) - total credit (payments)
 * Balance > 0  => we owe the supplier this amount
 * Balance = 0  => account is settled
 * Balance < 0  => advance payment, which is NOT allowed in this business
 */
class SupplierLedgerService
{
    /**
     * Get the supplier's outstanding balance.
     * Pass $beforeDate to get the balance before that date (used as the ledger opening balance in Step 5).
     */
    public function balance(int $supplierId, ?string $beforeDate = null): float
    {
        $query = SupplierTransaction::where('supplier_id', $supplierId);

        if ($beforeDate) {
            $query->where('transaction_date', '<', $beforeDate);
        }

        // Sum debits and credits in a single query
        $totals = $query->selectRaw("
                COALESCE(SUM(CASE WHEN type = 'debit'  THEN amount ELSE 0 END), 0) AS total_debit,
                COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) AS total_credit
            ")
            ->first();

        return round((float) $totals->total_debit - (float) $totals->total_credit, 2);
    }

    /**
     * Lock the supplier row.
     * Call this inside DB::transaction BEFORE making any money-related change for this supplier,
     * so two simultaneous requests cannot both pass the balance check.
     */
    public function lockSupplier(int $supplierId): Supplier
    {
        return Supplier::lockForUpdate()->findOrFail($supplierId);
    }

    /**
     * Call this AFTER all changes are made.
     * If the balance goes negative, a ValidationException (422) is thrown
     * and DB::transaction rolls everything back.
     */
    public function ensureNotNegative(int $supplierId, string $field = 'amount'): void
    {
        $balance = $this->balance($supplierId);

        if ($balance < 0) {
            throw ValidationException::withMessages([
                $field => 'Not allowed: we would be Rs '.number_format(abs($balance)).' in advance with this supplier. '
                    .'Payment cannot be more than what we owe.',
            ]);
        }
    }
}