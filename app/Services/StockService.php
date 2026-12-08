<?php

namespace App\Services;

use App\Models\CylinderSize;
use App\Models\Stock;
use Illuminate\Validation\ValidationException;

/**
 * All stock changes (filled / empty cylinders) happen here, per branch.
 * Purchase and Sales both use this class so the calculation stays in one place.
 * Always call these methods inside DB::transaction.
 */
class StockService
{
    /**
     * Stock effect of a refill purchase in a branch: for each cylinder, empty - 1 and filled + 1.
     *
     * $oldItems = previous items (empty array for a new purchase)
     * $newItems = new items      (empty array when a purchase is deleted)
     *
     * Only the net difference per size + regulator is applied.
     * Example: 5 before, 4 now => net -1 => filled -1, empty +1.
     */
    public function syncRefill(int $branchId, iterable $oldItems, iterable $newItems): void
    {
        $net = [];

        foreach ($oldItems as $item) {
            $key = $item['cylinder_size_id'].'-'.$item['regulator_number'];
            $net[$key] = ($net[$key] ?? 0) - (int) $item['quantity'];
        }

        foreach ($newItems as $item) {
            $key = $item['cylinder_size_id'].'-'.$item['regulator_number'];
            $net[$key] = ($net[$key] ?? 0) + (int) $item['quantity'];
        }

        // Lock rows in the same order every time (avoids deadlocks)
        ksort($net);

        foreach ($net as $key => $quantity) {
            if ($quantity === 0) {
                continue;
            }

            [$cylinderSizeId, $regulatorNumber] = array_map('intval', explode('-', $key));

            $this->adjust($branchId, $cylinderSizeId, $regulatorNumber, filledChange: +$quantity, emptyChange: -$quantity);
        }
    }

    /**
     * Stock effect of a NEW cylinder purchase in a branch: nothing goes out,
     * cylinders only come in. "filled" items add to filled, "empty" items add to empty.
     *
     * $oldItems = previous items (empty array for a new purchase)
     * $newItems = new items      (empty array when a purchase is deleted)
     * Only the net difference per size + regulator is applied.
     */
    public function syncNewCylinders(int $branchId, iterable $oldItems, iterable $newItems): void
    {
        $filled = [];
        $empty = [];

        // Reverse the old items
        foreach ($oldItems as $item) {
            $key = $item['cylinder_size_id'].'-'.$item['regulator_number'];
            if ($item['condition'] === 'empty') {
                $empty[$key] = ($empty[$key] ?? 0) - (int) $item['quantity'];
            } else {
                $filled[$key] = ($filled[$key] ?? 0) - (int) $item['quantity'];
            }
        }

        // Apply the new items
        foreach ($newItems as $item) {
            $key = $item['cylinder_size_id'].'-'.$item['regulator_number'];
            if ($item['condition'] === 'empty') {
                $empty[$key] = ($empty[$key] ?? 0) + (int) $item['quantity'];
            } else {
                $filled[$key] = ($filled[$key] ?? 0) + (int) $item['quantity'];
            }
        }

        $keys = array_unique(array_merge(array_keys($filled), array_keys($empty)));
        sort($keys);   // same lock order every time (avoids deadlocks)

        foreach ($keys as $key) {
            $filledChange = $filled[$key] ?? 0;
            $emptyChange = $empty[$key] ?? 0;

            if ($filledChange === 0 && $emptyChange === 0) {
                continue;
            }

            [$cylinderSizeId, $regulatorNumber] = array_map('intval', explode('-', $key));

            // 422 if reversing would go below zero (e.g. those cylinders were already sold)
            $this->adjust($branchId, $cylinderSizeId, $regulatorNumber, $filledChange, $emptyChange);
        }
    }

    /**
     * Stock effect of a cylinder sale in a branch:
     * filled - quantity (given to customer), empty + empty_returned (received from customer).
     *
     * $oldItems = previous items (empty array for a new sale)
     * $newItems = new items      (empty array when a sale is deleted)
     * Only the net difference per size + regulator is applied.
     */
    public function syncSale(int $branchId, iterable $oldItems, iterable $newItems): void
    {
        $filled = [];
        $empty = [];

        // Reverse the old items: filled back, empties out
        foreach ($oldItems as $item) {
            $key = $item['cylinder_size_id'].'-'.$item['regulator_number'];
            $filled[$key] = ($filled[$key] ?? 0) + (int) $item['quantity'];
            $empty[$key] = ($empty[$key] ?? 0) - (int) $item['empty_returned'];
        }

        // Apply the new items: filled out, empties in
        foreach ($newItems as $item) {
            $key = $item['cylinder_size_id'].'-'.$item['regulator_number'];
            $filled[$key] = ($filled[$key] ?? 0) - (int) $item['quantity'];
            $empty[$key] = ($empty[$key] ?? 0) + (int) $item['empty_returned'];
        }

        $keys = array_unique(array_merge(array_keys($filled), array_keys($empty)));
        sort($keys);   // same lock order every time (avoids deadlocks)

        foreach ($keys as $key) {
            $filledChange = $filled[$key] ?? 0;
            $emptyChange = $empty[$key] ?? 0;

            if ($filledChange === 0 && $emptyChange === 0) {
                continue;
            }

            [$cylinderSizeId, $regulatorNumber] = array_map('intval', explode('-', $key));

            $this->adjust($branchId, $cylinderSizeId, $regulatorNumber, $filledChange, $emptyChange);
        }
    }

    /**
     * Lock the branch's stock row and change filled / empty.
     * Throws ValidationException (422) if a quantity would go below zero.
     */
    public function adjust(int $branchId, int $cylinderSizeId, int $regulatorNumber, int $filledChange, int $emptyChange): Stock
    {
        // Without the user's branch filter: rejecting a transfer gives cylinders back to the other branch
        $stock = Stock::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->where('cylinder_size_id', $cylinderSizeId)
            ->where('regulator_number', $regulatorNumber)
            ->lockForUpdate()
            ->first();

        if (! $stock) {
            $stock = new Stock([
                'branch_id' => $branchId,
                'cylinder_size_id' => $cylinderSizeId,
                'regulator_number' => $regulatorNumber,
                'filled_quantity' => 0,
                'empty_quantity' => 0,
            ]);
        }

        $newFilled = $stock->filled_quantity + $filledChange;
        $newEmpty = $stock->empty_quantity + $emptyChange;

        if ($newEmpty < 0) {
            throw ValidationException::withMessages([
                'stock' => 'Not enough empty cylinders in this branch: '.$this->label($cylinderSizeId, $regulatorNumber)
                    ." has {$stock->empty_quantity}, ".abs($emptyChange).' needed.',
            ]);
        }

        if ($newFilled < 0) {
            throw ValidationException::withMessages([
                'stock' => 'Not enough filled cylinders in this branch: '.$this->label($cylinderSizeId, $regulatorNumber)
                    ." has {$stock->filled_quantity}, ".abs($filledChange).' needed.',
            ]);
        }

        $stock->filled_quantity = $newFilled;
        $stock->empty_quantity = $newEmpty;
        $stock->save();

        return $stock;
    }

    /** Name for error messages, e.g. "Domestic 11.8 kg (reg 22)" */
    private function label(int $cylinderSizeId, int $regulatorNumber): string
    {
        $size = CylinderSize::find($cylinderSizeId);
        // Add the weight only when the name does not already have it (e.g. "Domestic" vs "15kg")
        $name = ! $size ? "Cylinder #{$cylinderSizeId}"
            : (preg_match('/\d/', $size->name) ? $size->name : $size->name.' '.(float) $size->weight.' kg');

        return "{$name} (reg {$regulatorNumber})";
    }
}
