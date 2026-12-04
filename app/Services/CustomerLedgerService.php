<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\CylinderReturn;
use App\Models\CylinderSize;
use App\Models\SaleItem;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Customer account (ledger) calculations.
 *
 * Balance = total debit (sale bills) - total credit (payments received)
 * Balance > 0  => customer owes us this amount (receivable)
 * Balance = 0  => account is settled
 * Balance < 0  => customer advance, which is NOT allowed
 */
class CustomerLedgerService
{
    /**
     * Customer's outstanding balance.
     * Pass $beforeDate to get the balance before that date (used as the ledger opening balance).
     */
    public function balance(int $customerId, ?string $beforeDate = null): float
    {
        $query = CustomerTransaction::where('customer_id', $customerId);

        if ($beforeDate) {
            $query->where('transaction_date', '<', $beforeDate);
        }

        $totals = $query->selectRaw("
                COALESCE(SUM(CASE WHEN type = 'debit'  THEN amount ELSE 0 END), 0) AS total_debit,
                COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) AS total_credit
            ")
            ->first();

        return round((float) $totals->total_debit - (float) $totals->total_credit, 2);
    }

    /**
     * Lock the customer row. Call inside DB::transaction BEFORE any money change for this customer,
     * so two simultaneous requests cannot both pass the balance check.
     */
    public function lockCustomer(int $customerId): Customer
    {
        return Customer::lockForUpdate()->findOrFail($customerId);
    }

    /**
     * Call AFTER all changes. If the balance goes negative, throws ValidationException (422)
     * and DB::transaction rolls everything back.
     */
    public function ensureNotNegative(int $customerId, string $field = 'amount'): void
    {
        $balance = $this->balance($customerId);

        if ($balance < 0) {
            throw ValidationException::withMessages([
                $field => 'Not allowed: the customer would be Rs '.number_format(abs($balance)).' in advance. '
                    .'Payment cannot be more than what the customer owes.',
            ]);
        }
    }

    /**
     * Empty cylinders the customer still has to return, per size + regulator.
     * Pending = (quantity sold - empties returned at sale) - empties returned later.
     * Rows with zero pending are left out unless $includeZero is true.
     */
    public function pendingCylinders(int $customerId, bool $includeZero = false): Collection
    {
        $notReturnedAtSale = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.customer_id', $customerId)
            ->groupBy('sale_items.cylinder_size_id', 'sale_items.regulator_number')
            ->selectRaw('sale_items.cylinder_size_id, sale_items.regulator_number,
                SUM(sale_items.quantity - sale_items.empty_returned) AS qty')
            ->get();

        // Every branch: a customer can return cylinders at any branch
        $returnedLater = CylinderReturn::withoutGlobalScope('user_branch')->where('customer_id', $customerId)
            ->groupBy('cylinder_size_id', 'regulator_number')
            ->selectRaw('cylinder_size_id, regulator_number, SUM(quantity) AS qty')
            ->get();

        $pending = [];

        foreach ($notReturnedAtSale as $row) {
            $key = $row->cylinder_size_id.'-'.$row->regulator_number;
            $pending[$key] = ($pending[$key] ?? 0) + (int) $row->qty;
        }

        foreach ($returnedLater as $row) {
            $key = $row->cylinder_size_id.'-'.$row->regulator_number;
            $pending[$key] = ($pending[$key] ?? 0) - (int) $row->qty;
        }

        $sizes = CylinderSize::whereIn('id', collect(array_keys($pending))->map(fn ($k) => (int) explode('-', $k)[0]))
            ->get()
            ->keyBy('id');

        return collect($pending)
            ->filter(fn ($qty) => $includeZero || $qty !== 0)
            ->map(function ($qty, $key) use ($sizes) {
                [$sizeId, $regulator] = array_map('intval', explode('-', $key));

                return [
                    'cylinder_size_id' => $sizeId,
                    'cylinder_size' => $sizes[$sizeId]->name ?? null,
                    'weight' => $sizes[$sizeId]->weight ?? null,
                    'regulator_number' => $regulator,
                    'pending' => $qty,
                ];
            })
            ->values();
    }

    /**
     * Pending empties of one size + regulator (0 if none).
     */
    public function pendingFor(int $customerId, int $cylinderSizeId, int $regulatorNumber): int
    {
        $row = $this->pendingCylinders($customerId, true)
            ->first(fn ($r) => $r['cylinder_size_id'] === $cylinderSizeId && $r['regulator_number'] === $regulatorNumber);

        return $row['pending'] ?? 0;
    }

    /**
     * Call AFTER a sale is changed or deleted. If the customer has already returned more empties
     * than are now pending, throws ValidationException (422) so the change is rolled back.
     */
    public function ensurePendingNotNegative(int $customerId, string $field = 'items'): void
    {
        $negative = $this->pendingCylinders($customerId)->first(fn ($row) => $row['pending'] < 0);

        if ($negative) {
            throw ValidationException::withMessages([
                $field => "This change is not allowed: the customer has already returned more empty "
                    ."{$negative['cylinder_size']} regulator {$negative['regulator_number']} cylinders than would be pending. "
                    .'Delete the cylinder return first.',
            ]);
        }
    }
}
