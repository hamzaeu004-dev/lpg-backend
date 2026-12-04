<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Branch\StoreBranchRequest;
use App\Http\Requests\Branch\UpdateBranchRequest;
use App\Models\Branch;
use App\Models\ProductStockMovement;
use App\Models\Purchase;
use App\Models\Stock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Throwable;

class BranchController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'Branches retrieved successfully.',
                'data' => Branch::ofUserBranch()->orderBy('id')->get(),
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch branches.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreBranchRequest $request): JsonResponse
    {
        try {
            $branch = Branch::create($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Branch created successfully.',
                'data' => $branch,
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create branch.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'Branch retrieved successfully.',
                'data' => Branch::ofUserBranch()->findOrFail($id),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Branch not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch branch.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateBranchRequest $request, $id): JsonResponse
    {
        try {
            $branch = Branch::findOrFail($id);
            $branch->update($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Branch updated successfully.',
                'data' => $branch,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Branch not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update branch.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $branch = Branch::findOrFail($id);

            // A branch with stock or purchases cannot be deleted (its history would be lost)
            if (Stock::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || Purchase::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || ProductStockMovement::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This branch has stock or purchases and cannot be deleted. Deactivate it instead.',
                ], 422);
            }

            $branch->delete();

            return response()->json([
                'status' => true,
                'message' => 'Branch deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Branch not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete branch.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}