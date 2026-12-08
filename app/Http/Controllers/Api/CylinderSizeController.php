<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCylinderSizeRequest;
use App\Http\Requests\UpdateCylinderSizeRequest;
use App\Models\CylinderSize;
use App\Models\PurchaseItem;
use App\Models\SaleItem;
use App\Models\Stock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Throwable;

class CylinderSizeController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'Cylinder weights retrieved successfully.',
                'data' => CylinderSize::orderBy('weight')->get(),
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cylinder weights.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreCylinderSizeRequest $request): JsonResponse
    {
        try {
            $cylinderSize = CylinderSize::create($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Cylinder weight created successfully.',
                'data' => $cylinderSize->fresh(),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create cylinder weight.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'Cylinder weight retrieved successfully.',
                'data' => CylinderSize::findOrFail($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder weight not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cylinder weight.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateCylinderSizeRequest $request, $id): JsonResponse
    {
        try {
            $cylinderSize = CylinderSize::findOrFail($id);
            $cylinderSize->update($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Cylinder weight updated successfully.',
                'data' => $cylinderSize,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder weight not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update cylinder weight.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $cylinderSize = CylinderSize::findOrFail($id);

            // A size used in stock, purchases or sales cannot be deleted (history would break)
            $inUse = Stock::withoutGlobalScope('user_branch')->where('cylinder_size_id', $id)->exists()
                || PurchaseItem::where('cylinder_size_id', $id)->exists()
                || SaleItem::where('cylinder_size_id', $id)->exists();

            if ($inUse) {
                return response()->json([
                    'status' => false,
                    'message' => 'This cylinder weight is used in stock, purchases or sales and cannot be deleted. Deactivate it instead.',
                ], 422);
            }

            $cylinderSize->delete();

            return response()->json([
                'status' => true,
                'message' => 'Cylinder weight deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder weight not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete cylinder weight.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
