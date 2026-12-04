<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Product;
use App\Models\ProductStockMovement;
use App\Models\SaleProductItem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Products (regulators, pipes, stoves ...). Prices are the same in every branch;
 * each branch has its own stock (see ProductStockController).
 */
class ProductController extends Controller
{
    /**
     * Products with their stock in each branch and the total.
     * Optional filter: branch_id (stock of that branch only). A branch user only sees their branch's stock.
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        try {
            $branchId = $filters['branch_id'] ?? null;

            $products = Product::with([
                'category',
                'stocks' => fn ($q) => $q->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->with('branch:id,name,code'),
            ])
                ->latest()
                ->get()
                ->each(fn ($product) => $product->setAttribute('stock_total', $product->stocks->sum('quantity')));

            return response()->json([
                'status' => true,
                'message' => 'Products fetched successfully.',
                'data' => $products,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch products.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        try {
            $product = Product::create($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Product created successfully.',
                'data' => $product->load('category'),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create product.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $product = Product::with(['category', 'stocks.branch:id,name,code'])->findOrFail($id);
            $product->setAttribute('stock_total', $product->stocks->sum('quantity'));

            return response()->json([
                'status' => true,
                'message' => 'Product fetched successfully.',
                'data' => $product,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch product.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateProductRequest $request, $id): JsonResponse
    {
        try {
            $product = Product::findOrFail($id);
            $product->update($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Product updated successfully.',
                'data' => $product->load('category'),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update product.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $product = Product::findOrFail($id);

            // A product with stock history in any branch cannot be deleted (the history would be lost)
            if (ProductStockMovement::withoutGlobalScope('user_branch')->where('product_id', $product->id)->exists()
                || SaleProductItem::where('product_id', $product->id)->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This product has stock history or sales and cannot be deleted. Deactivate it instead.',
                ], 422);
            }

            $product->delete();

            return response()->json([
                'status' => true,
                'message' => 'Product deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Product not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete product.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
