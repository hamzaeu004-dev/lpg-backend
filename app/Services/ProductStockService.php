<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\ProductStockMovement;
use App\Models\SaleProductItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Branch-wise product stock in one place:
 * - move(): stock in / stock out of one product in one branch, with a history row
 * - syncBillProducts(): products on a cylinder sale or gas sale bill (stock goes out when sold,
 *   comes back when the bill is edited or deleted)
 * Call these inside a DB transaction.
 */
class ProductStockService
{
    /**
     * Change the stock of one product in one branch and keep a history row.
     * Stock never goes below zero (422 instead).
     *
     * @param  array  $links  optional ['sale_id' | 'gas_sale_id' | 'product_sale_id' => ..] when a bill moved the stock
     */
    public function move(
        int $branchId,
        Product $product,
        string $type,
        int $quantity,
        string $date,
        ?string $note = null,
        array $links = [],
        string $errorKey = 'quantity'
    ): ProductStockMovement {
        // One row per branch + product, created on the first stock in
        $stock = ProductStock::withoutGlobalScope('user_branch')
            ->where('branch_id', $branchId)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->first()
            ?? new ProductStock(['branch_id' => $branchId, 'product_id' => $product->id, 'quantity' => 0]);

        if ($type === ProductStockMovement::TYPE_IN) {
            $stock->quantity += $quantity;
        } else {
            if ($quantity > $stock->quantity) {
                throw ValidationException::withMessages([
                    $errorKey => "Only {$stock->quantity} {$product->name} in stock in this branch.",
                ]);
            }
            $stock->quantity -= $quantity;
        }

        $stock->save();

        return ProductStockMovement::create([
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'type' => $type,
            'quantity' => $quantity,
            'balance_after' => $stock->quantity,
            'movement_date' => $date,
            'note' => $note,
            'user_id' => auth()->id(),
            'sale_id' => $links['sale_id'] ?? null,
            'gas_sale_id' => $links['gas_sale_id'] ?? null,
            'product_sale_id' => $links['product_sale_id'] ?? null,
        ]);
    }

    /**
     * Products total of bill lines: sum of quantity x rate (before anything is saved).
     */
    public function productsTotal(array $items): float
    {
        return round(collect($items)->sum(fn ($i) => round((int) $i['quantity'] * (float) $i['rate'], 2)), 2);
    }

    /**
     * Make the products on a bill equal to $items and move only the difference in stock.
     * $billColumn: 'sale_id' (cylinder sale), 'gas_sale_id' (gas sale) or 'product_sale_id' (product sale).
     * $items: [['product_id' => .., 'quantity' => .., 'rate' => ..], ...]  ([] removes all products)
     * $action: 'sold' (new bill), 'edited' or 'deleted' — used in the history note.
     *
     * Returns the products total of the bill.
     */
    public function syncBillProducts(string $billColumn, Model $bill, array $items, string $action = 'sold'): float
    {
        $oldItems = SaleProductItem::where($billColumn, $bill->id)->get()->keyBy('product_id');
        $newItems = collect($items)->keyBy(fn ($i) => (int) $i['product_id']);

        $products = Product::whereIn('id', $oldItems->keys()->merge($newItems->keys())->unique())
            ->get()
            ->keyBy('id');

        // Stock out on the bill date for a new bill; corrections are recorded today
        $date = $action === 'sold' ? $bill->sale_date->format('Y-m-d') : now()->toDateString();
        $note = 'Sale '.$bill->invoice_number.($action === 'sold' ? '' : ' '.$action);
        $links = [$billColumn => $action === 'deleted' ? null : $bill->id];

        foreach ($products as $productId => $product) {
            $oldQty = (int) ($oldItems[$productId]->quantity ?? 0);
            $newQty = (int) ($newItems[$productId]['quantity'] ?? 0);
            $diff = $newQty - $oldQty;

            if ($diff > 0) {
                // Selling more of a product: it must be active
                if (! $product->status) {
                    throw ValidationException::withMessages([
                        'products' => "{$product->name} is inactive and cannot be sold.",
                    ]);
                }
                $this->move($bill->branch_id, $product, ProductStockMovement::TYPE_OUT, $diff, $date, $note, $links, 'products');
            } elseif ($diff < 0) {
                $this->move($bill->branch_id, $product, ProductStockMovement::TYPE_IN, -$diff, $date, $note, $links, 'products');
            }
        }

        // Replace the bill lines (a line kept from before keeps its old purchase price)
        SaleProductItem::where($billColumn, $bill->id)->delete();

        $total = 0;
        foreach ($newItems as $productId => $item) {
            $lineTotal = round((int) $item['quantity'] * (float) $item['rate'], 2);
            $total += $lineTotal;

            SaleProductItem::create([
                $billColumn => $bill->id,
                'product_id' => $productId,
                'quantity' => (int) $item['quantity'],
                'rate' => $item['rate'],
                'purchase_price' => $oldItems[$productId]->purchase_price ?? $products[$productId]->purchase_price,
                'total_price' => $lineTotal,
            ]);
        }

        return round($total, 2);
    }
}
