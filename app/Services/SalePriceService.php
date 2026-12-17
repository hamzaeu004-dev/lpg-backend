<?php

namespace App\Services;

use App\Models\CylinderSize;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\SalePrice;
use Illuminate\Support\Collection;

class SalePriceService
{
    /** Key of the gas (per kg) price; a cylinder price uses its cylinder size id */
    public const GAS = 'gas';

    /** Newest price row of each item, keyed by 'gas' or the cylinder size id */
    public function current(): Collection
    {
        return SalePrice::whereIn('id', SalePrice::selectRaw('MAX(id)')->groupBy('cylinder_size_id'))
            ->with('creator:id,name')
            ->get()
            ->toBase() // plain collection: keys below are not the row ids
            ->keyBy(fn ($p) => $p->cylinder_size_id ?? self::GAS);
    }

    /**
     * What each item cost at its last priced gas purchase (any branch), keyed like current().
     * Gas per kg comes from the cylinder opened for parchun, without the kg that never comes out of it.
     */
    public function costs(): Collection
    {
        $sizes = CylinderSize::get()->keyBy('id');

        $items = PurchaseItem::query()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchases.purchase_type', Purchase::TYPE_REFILL)
            ->where('purchases.status', Purchase::STATUS_COMPLETED)
            ->where('purchase_items.quantity', '>', 0)
            ->where('purchase_items.total_price', '>', 0)
            ->orderByDesc('purchases.purchase_date')
            ->orderByDesc('purchase_items.id')
            ->get(['purchase_items.cylinder_size_id', 'purchase_items.quantity', 'purchase_items.total_price'])
            ->unique('cylinder_size_id'); // keeps the newest of each size

        $costs = $items->mapWithKeys(fn ($i) => [$i->cylinder_size_id => round($i->total_price / $i->quantity, 2)]);

        $parchun = $items->first(fn ($i) => $sizes[$i->cylinder_size_id]?->for_parchun);
        if ($parchun) {
            $size = $sizes[$parchun->cylinder_size_id];
            $sellableKg = (float) $size->weight - (float) $size->parchun_loss_kg;
            if ($sellableKg > 0) {
                $costs[self::GAS] = round($costs[$size->id] / $sellableKg, 2);
            }
        }

        return $costs;
    }
}
