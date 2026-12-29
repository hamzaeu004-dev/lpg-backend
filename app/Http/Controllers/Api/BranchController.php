<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Branch\StoreBranchRequest;
use App\Http\Requests\Branch\UpdateBranchRequest;
use App\Models\Branch;
use App\Models\CashEntry;
use App\Models\VehicleExpense;
use App\Models\VehicleReceipt;
use App\Models\Staff;
use App\Models\StaffPayment;
use App\Models\Customer;
use App\Models\MilkEntry;
use App\Models\MilkParty;
use App\Models\ProductStockMovement;
use App\Models\Purchase;
use App\Models\Stock;
use App\Models\StockTransfer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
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
            $branch = DB::transaction(function () use ($request) {
                $branch = Branch::create($request->validated());
                $this->keepOneMain($branch);

                return $branch;
            });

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
            $validated = $request->validated();

            // There must always be a main branch: make another branch main instead of unticking this one
            if ($branch->is_main && array_key_exists('is_main', $validated) && ! $validated['is_main']) {
                return response()->json([
                    'status' => false,
                    'message' => 'This is the main branch. To change it, edit another branch and make that one main.',
                ], 422);
            }

            DB::transaction(function () use ($branch, $validated) {
                $branch->update($validated);
                $this->keepOneMain($branch);
            });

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

            if ($branch->is_main) {
                return response()->json([
                    'status' => false,
                    'message' => 'The main branch cannot be deleted.',
                ], 422);
            }

            // A branch with stock, purchases or customers cannot be deleted (its history would be lost)
            if (Stock::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || Purchase::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || ProductStockMovement::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || StockTransfer::where('from_branch_id', $branch->id)->orWhere('to_branch_id', $branch->id)->exists()
                || CashEntry::touchingBranch((int) $branch->id)->exists()
                || VehicleReceipt::where('branch_id', $branch->id)->exists()
                || Staff::where('branch_id', $branch->id)->exists()
                || StaffPayment::where('branch_id', $branch->id)->exists()
                || VehicleExpense::where('branch_id', $branch->id)->exists()
                || MilkParty::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || MilkEntry::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()
                || Customer::withoutGlobalScope('user_branch')->where('branch_id', $branch->id)->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This branch has stock, purchases, customers, cash or milk records and cannot be deleted. Deactivate it instead.',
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

    /** Only one main branch: when this one is main, the others are not */
    private function keepOneMain(Branch $branch): void
    {
        if ($branch->is_main) {
            Branch::where('id', '!=', $branch->id)->where('is_main', true)->update(['is_main' => false]);
        }
    }
}
