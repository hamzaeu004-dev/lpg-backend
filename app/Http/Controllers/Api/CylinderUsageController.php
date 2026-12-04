<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CylinderUsage\StoreCylinderUsageRequest;
use App\Models\CylinderUsage;
use App\Services\StockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shop cylinder used up for loose gas sales.
 * When a filled cylinder in the shop becomes empty from selling loose gas,
 * staff records it here: filled - quantity, empty + quantity.
 */
class CylinderUsageController extends Controller
{
    public function __construct(private StockService $stockService)
    {
    }

    /**
     * Optional filters: branch_id, from, to
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $usages = CylinderUsage::with(['branch:id,name,code', 'cylinderSize:id,name,weight'])
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('usage_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('usage_date', '<=', $date))
                ->orderByDesc('usage_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Cylinder usages retrieved successfully.',
                'data' => [
                    'usages' => $usages,
                    'total_quantity' => $usages->sum('quantity'),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cylinder usages.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreCylinderUsageRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $usage = DB::transaction(function () use ($validated) {

                $usage = CylinderUsage::create($validated);

                // Filled cylinder became empty (422 if the branch has no filled cylinder of this type)
                $this->stockService->adjust(
                    $validated['branch_id'],
                    $validated['cylinder_size_id'],
                    $validated['regulator_number'],
                    filledChange: -$validated['quantity'],
                    emptyChange: $validated['quantity']
                );

                return $usage;
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder usage recorded successfully.',
                'data' => $usage->load(['branch:id,name,code', 'cylinderSize:id,name,weight']),
            ], 201);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to record cylinder usage.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Undo a wrong entry: filled + quantity, empty - quantity.
     */
    public function destroy($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {

                $usage = CylinderUsage::lockForUpdate()->findOrFail($id);

                // 422 if those empties were already sent to the plant
                $this->stockService->adjust(
                    $usage->branch_id,
                    $usage->cylinder_size_id,
                    $usage->regulator_number,
                    filledChange: $usage->quantity,
                    emptyChange: -$usage->quantity
                );

                $usage->delete();
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder usage deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder usage not found.',
            ], 404);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete cylinder usage.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
