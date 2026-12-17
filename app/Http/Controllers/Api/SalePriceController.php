<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CylinderSize;
use App\Models\SalePrice;
use App\Services\SalePriceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One sale price for gas per kg and for each cylinder, the same in every branch.
 * The sale forms fill these in; bills already saved keep their own rates.
 */
class SalePriceController extends Controller
{
    public function __construct(private SalePriceService $prices)
    {
    }

    /** Sale Prices form: price, purchase cost and the last changes */
    public function index(): JsonResponse
    {
        try {
            $current = $this->prices->current();
            $costs = $this->prices->costs();

            $row = function ($key, $size) use ($current, $costs) {
                $set = $current->get($key);
                $cost = $costs->get($key);

                return [
                    'cylinder_size_id' => $size?->id,
                    'name' => $size->name ?? 'Gas',
                    'weight' => $size ? (float) $size->weight : null,
                    'price' => $set ? (float) $set->price : null,
                    'cost' => $cost,
                    // The purchase cost has changed since this price was set: the price needs a look
                    'old_cost' => $set && $set->cost !== null && $cost !== null && (float) $set->cost !== $cost ? (float) $set->cost : null,
                    'changed_at' => $set?->created_at,
                    'changed_by' => $set?->creator?->name,
                ];
            };

            return response()->json([
                'status' => true,
                'message' => 'Sale prices retrieved successfully.',
                'data' => [
                    'prices' => collect([$row(SalePriceService::GAS, null)])
                        ->merge(CylinderSize::where('status', true)->orderBy('weight')->get()->map(fn ($s) => $row($s->id, $s))),
                    'history' => SalePrice::with(['cylinderSize:id,name,weight', 'creator:id,name'])->latest('id')->limit(50)->get(),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch sale prices.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Only the prices, for the sale forms (no purchase cost) */
    public function current(): JsonResponse
    {
        try {
            $current = $this->prices->current();

            return response()->json([
                'status' => true,
                'message' => 'Sale prices retrieved successfully.',
                'data' => [
                    'gas_per_kg' => $current->has(SalePriceService::GAS) ? (float) $current[SalePriceService::GAS]->price : null,
                    // cylinder size id => price of one cylinder
                    'cylinders' => (object) $current->except(SalePriceService::GAS)->map(fn ($p) => (float) $p->price)->all(),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch sale prices.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Save one or more prices. Sending the same price again means "keep it" after the purchase cost changed. */
    public function store(Request $request): JsonResponse
    {
        // Outside try: invalid input returns Laravel's normal 422 response
        $validated = $request->validate([
            'prices' => 'required|array|min:1',
            'prices.*.cylinder_size_id' => 'nullable|distinct|exists:cylinder_sizes,id', // empty = gas per kg
            'prices.*.price' => 'required|numeric|min:0.01|max:9999999',
        ], [
            'prices.*.price.min' => 'The price must be more than 0.',
        ]);

        try {
            $current = $this->prices->current();
            $costs = $this->prices->costs();

            $saved = DB::transaction(function () use ($validated, $current, $costs, $request) {
                $saved = 0;
                foreach ($validated['prices'] as $new) {
                    $sizeId = $new['cylinder_size_id'] ?? null;
                    $key = $sizeId ?? SalePriceService::GAS;
                    $price = round((float) $new['price'], 2);
                    $old = $current->get($key);

                    $sameCost = $old && ($costs->get($key) === null || ($old->cost !== null && (float) $old->cost === $costs->get($key)));
                    if ($old && (float) $old->price === $price && $sameCost) {
                        continue; // nothing changed
                    }

                    SalePrice::create([
                        'cylinder_size_id' => $sizeId,
                        'price' => $price,
                        'cost' => $costs->get($key),
                        'created_by' => $request->user()->id,
                    ]);
                    $saved++;
                }

                return $saved;
            });

            return response()->json([
                'status' => true,
                'message' => $saved ? 'Sale prices saved. New bills use them from now on.' : 'No price was changed.',
                'data' => ['saved' => $saved],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save sale prices.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
