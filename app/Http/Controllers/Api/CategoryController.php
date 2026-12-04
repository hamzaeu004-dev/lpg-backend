<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Product categories (e.g. Regulators, Pipes, Stoves).
 */
class CategoryController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            $categories = Category::withCount('products')->orderBy('name')->get();

            return response()->json([
                'status' => true,
                'message' => 'Categories retrieved successfully.',
                'data' => $categories,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch categories.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:categories,name',
            'description' => 'nullable|string',
            'status' => 'sometimes|boolean',
        ]);

        try {
            $category = Category::create($validated);

            return response()->json([
                'status' => true,
                'message' => 'Category created successfully.',
                'data' => $category->refresh(),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create category.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('categories', 'name')->ignore($id)],
            'description' => 'sometimes|nullable|string',
            'status' => 'sometimes|boolean',
        ]);

        try {
            $category = Category::findOrFail($id);
            $category->update($validated);

            return response()->json([
                'status' => true,
                'message' => 'Category updated successfully.',
                'data' => $category,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Category not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update category.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $category = Category::findOrFail($id);

            // The products table deletes products with their category, so never delete a category that has products
            if ($category->products()->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This category has products. Move or delete those products first, or deactivate the category.',
                ], 422);
            }

            $category->delete();

            return response()->json([
                'status' => true,
                'message' => 'Category deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Category not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete category.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
