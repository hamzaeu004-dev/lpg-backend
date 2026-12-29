<?php

namespace App\Services;

use App\Models\CylinderSize;
use Illuminate\Support\Facades\DB;

/**
 * What one FILLED cylinder of each weight is worth, taken from the latest priced purchase:
 *   gas refill          -> empty value of the cylinder + gas price paid per cylinder
 *   new filled cylinder -> cylinder price + gas price
 * A weight never bought with a price keeps the "Filled value" typed in Cylinder Weights.
 */
class CylinderValueService
{
    /** @return array<int, float> cylinder_size_id => value of one filled cylinder */
    public function filledValues(): array
    {
        $sizes = CylinderSize::get(['id', 'empty_value', 'filled_value']);

        return $sizes->mapWithKeys(function ($size) {
            $item = DB::table('purchase_items')
                ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                ->where('purchase_items.cylinder_size_id', $size->id)
                ->where('purchase_items.total_price', '>', 0)
                // Empty new cylinders have no filled price
                ->where(fn ($q) => $q->where('purchases.purchase_type', 'refill')->orWhere('purchase_items.condition', 'filled'))
                ->orderByDesc('purchases.purchase_date')
                ->orderByDesc('purchase_items.id')
                ->first(['purchases.purchase_type', 'purchase_items.quantity', 'purchase_items.total_price']);

            if (! $item || $item->quantity < 1) {
                return [$size->id => (float) $size->filled_value];
            }

            $paid = (float) $item->total_price / $item->quantity;
            if ($item->purchase_type === 'refill') {
                $paid += (float) $size->empty_value;
            }

            return [$size->id => round($paid, 2)];
        })->all();
    }
}
