<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assets\SaveAssetRequest;
use App\Models\Asset;
use App\Models\Stock;
use App\Models\Vehicle;
use App\Services\CylinderValueService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Throwable;

/** What the business owns and what it is worth: cylinders, vehicles and other assets. */
class AssetController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            // Cylinders in stock in all branches: empties at the Empty value, filled at the purchase price
            $filledValues = app(CylinderValueService::class)->filledValues();
            $cylinders = Stock::withoutGlobalScope('user_branch')
                ->with('cylinderSize')
                ->get()
                ->groupBy('cylinder_size_id')
                ->map(function ($rows) use ($filledValues) {
                    $size = $rows->first()->cylinderSize;
                    $filled = (int) $rows->sum('filled_quantity');
                    $empty = (int) $rows->sum('empty_quantity');

                    return [
                        'id' => $size->id,
                        'name' => $size->name,
                        'weight' => (float) $size->weight,
                        'filled' => $filled,
                        'empty' => $empty,
                        'value' => round($filled * ($filledValues[$size->id] ?? 0) + $empty * (float) $size->empty_value, 2),
                    ];
                })
                ->filter(fn ($c) => $c['filled'] + $c['empty'] > 0)
                ->sortBy('weight')
                ->values();

            // Vehicles in use, valued at their buying price
            $vehicles = Vehicle::where('status', true)
                ->orderBy('name')
                ->get(['id', 'name', 'plate_number', 'purchase_price'])
                ->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'plate_number' => $v->plate_number,
                    'value' => (float) $v->purchase_price,
                ]);

            $assets = Asset::orderBy('name')->get()->map(fn ($a) => $a->toArray() + [
                'value' => round($a->quantity * (float) $a->unit_value, 2),
            ]);

            $summary = [
                'cylinders' => round($cylinders->sum('value'), 2),
                'vehicles' => round($vehicles->sum('value'), 2),
                'other' => round($assets->sum('value'), 2),
            ];
            $summary['total'] = round(array_sum($summary), 2);

            return response()->json([
                'status' => true,
                'message' => 'Assets retrieved successfully.',
                'data' => compact('summary', 'cylinders', 'vehicles', 'assets'),
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch assets.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(SaveAssetRequest $request): JsonResponse
    {
        try {
            $asset = Asset::create($request->validated() + ['created_by' => $request->user()->id]);

            return response()->json([
                'status' => true,
                'message' => 'Asset added successfully.',
                'data' => $asset,
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to add asset.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(SaveAssetRequest $request, $id): JsonResponse
    {
        try {
            $asset = Asset::findOrFail($id);
            $asset->update($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Asset updated successfully.',
                'data' => $asset,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Asset not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update asset.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            Asset::findOrFail($id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Asset deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Asset not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete asset.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
