<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Stock\StoreOpeningStockRequest;
use App\Models\Stock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class StockController extends Controller
{
    /**
     * Current stock per branch + size + regulator.
     * Optional filter: /api/stocks?branch_id=1
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: an invalid branch_id returns Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        try {
            $stocks = Stock::with(['branch:id,name,code', 'cylinderSize'])
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->orderBy('branch_id')
                ->orderBy('cylinder_size_id')
                ->orderBy('regulator_number')
                ->get()
                ->map(function ($stock) {
                    // Money value of this row: filled x filled value + empty x empty value
                    $filledValue = round($stock->filled_quantity * (float) $stock->cylinderSize->filled_value, 2);
                    $emptyValue = round($stock->empty_quantity * (float) $stock->cylinderSize->empty_value, 2);

                    return [
                        'id' => $stock->id,
                        'branch_id' => $stock->branch_id,
                        'branch' => $stock->branch->name,
                        'cylinder_size_id' => $stock->cylinder_size_id,
                        'cylinder_size' => $stock->cylinderSize->name,
                        'weight' => $stock->cylinderSize->weight,
                        'regulator_number' => $stock->regulator_number,
                        'filled_quantity' => $stock->filled_quantity,
                        'empty_quantity' => $stock->empty_quantity,
                        'total_cylinders' => $stock->filled_quantity + $stock->empty_quantity,
                        'filled_unit_value' => (float) $stock->cylinderSize->filled_value,
                        'empty_unit_value' => (float) $stock->cylinderSize->empty_value,
                        'filled_value' => $filledValue,
                        'empty_value' => $emptyValue,
                        'total_value' => round($filledValue + $emptyValue, 2),
                    ];
                });

            return response()->json([
                'status' => true,
                'message' => 'Stock retrieved successfully.',
                'data' => [
                    'stocks' => $stocks,
                    'summary' => [
                        'total_filled' => $stocks->sum('filled_quantity'),
                        'total_empty' => $stocks->sum('empty_quantity'),
                        'total_cylinders' => $stocks->sum('total_cylinders'),
                        'filled_value' => round($stocks->sum('filled_value'), 2),
                        'empty_value' => round($stocks->sum('empty_value'), 2),
                        'total_value' => round($stocks->sum('total_value'), 2),
                    ],
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch stock.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Opening stock of a branch: cylinders it already has when the system starts.
     * The values sent replace the current count for that branch + size + regulator.
     */
    public function opening(StoreOpeningStockRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            DB::transaction(function () use ($validated) {
                foreach ($validated['items'] as $item) {
                    Stock::updateOrCreate(
                        [
                            'branch_id' => $validated['branch_id'],
                            'cylinder_size_id' => $item['cylinder_size_id'],
                            'regulator_number' => $item['regulator_number'],
                        ],
                        [
                            'filled_quantity' => $item['filled_quantity'],
                            'empty_quantity' => $item['empty_quantity'],
                        ]
                    );
                }
            });

            $stocks = Stock::with(['branch:id,name,code', 'cylinderSize'])
                ->where('branch_id', $validated['branch_id'])
                ->orderBy('cylinder_size_id')
                ->orderBy('regulator_number')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Opening stock saved successfully.',
                'data' => $stocks,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save opening stock.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
