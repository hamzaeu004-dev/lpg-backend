<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\StoreProductStockRequest;
use App\Models\Product;
use App\Models\ProductStockMovement;
use App\Services\ProductStockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Branch-wise stock of products.
 * Each branch has its own stock. Stock in adds to a branch, stock out removes from it
 * (never below zero). Every entry is kept in product_stock_movements as history.
 */
class ProductStockController extends Controller
{
    public function __construct(private ProductStockService $stock)
    {
    }

    /**
     * Stock in / stock out for one product in one branch.
     */
    public function store(StoreProductStockRequest $request, $id): JsonResponse
    {
        try {
            $validated = $request->validated();

            $movement = DB::transaction(function () use ($validated, $id) {

                $product = Product::findOrFail($id);

                if ($validated['type'] === ProductStockMovement::TYPE_IN && ! $product->status) {
                    throw ValidationException::withMessages([
                        'product' => 'This product is inactive. Activate it before adding stock.',
                    ]);
                }

                // 422 if stock out is more than the branch has
                return $this->stock->move(
                    (int) $validated['branch_id'],
                    $product,
                    $validated['type'],
                    (int) $validated['quantity'],
                    $validated['movement_date'],
                    $validated['note'] ?? null
                );
            });

            return response()->json([
                'status' => true,
                'message' => $movement->type === ProductStockMovement::TYPE_IN ? 'Stock added.' : 'Stock removed.',
                'data' => $movement->load(['branch:id,name,code', 'product:id,name']),
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found.',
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
                'message' => 'Unable to save stock.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Stock history of one product. Optional filter: branch_id.
     * A branch user only sees their own branch (global branch scope).
     */
    public function history(Request $request, $id): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        try {
            $product = Product::findOrFail($id);

            $movements = ProductStockMovement::with(['branch:id,name,code', 'user:id,name'])
                ->where('product_id', $product->id)
                ->when($filters['branch_id'] ?? null, fn ($q, $branchId) => $q->where('branch_id', $branchId))
                ->orderByDesc('movement_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Stock history retrieved successfully.',
                'data' => [
                    'product' => $product->only(['id', 'name']),
                    'movements' => $movements,
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch stock history.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
