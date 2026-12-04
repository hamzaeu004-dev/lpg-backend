<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Suppliers\StoreSupplierRequest;
use App\Http\Requests\Suppliers\UpdateSupplierRequest;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Throwable;

class SupplierController extends Controller
{
    // All suppliers, each with "balance" = amount we still owe them
    public function index(): JsonResponse
    {
        try {
            $suppliers = Supplier::query()
                ->withSum(['transactions as total_debit' => fn ($q) => $q->where('type', 'debit')], 'amount')
                ->withSum(['transactions as total_credit' => fn ($q) => $q->where('type', 'credit')], 'amount')
                ->latest()
                ->get()
                ->each(function ($supplier) {
                    $supplier->setAttribute('balance', round((float) $supplier->total_debit - (float) $supplier->total_credit, 2));
                    unset($supplier->total_debit, $supplier->total_credit);
                });

            return response()->json([
                'status' => true,
                'message' => 'Suppliers retrieved successfully.',
                'data' => $suppliers,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch suppliers.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreSupplierRequest $request): JsonResponse
    {
        try {
            $supplier = Supplier::create($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Supplier created successfully.',
                'data' => $supplier->refresh(),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create supplier.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $supplier = Supplier::findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Supplier retrieved successfully.',
                'data' => $supplier,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch supplier.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateSupplierRequest $request, $id): JsonResponse
    {
        try {
            $supplier = Supplier::findOrFail($id);
            $supplier->update($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Supplier updated successfully.',
                'data' => $supplier,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update supplier.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $supplier = Supplier::findOrFail($id);

            // A supplier with purchases or ledger entries cannot be deleted (account history would be lost)
            if (Purchase::withoutGlobalScope('user_branch')->where('supplier_id', $supplier->id)->exists()
                || SupplierTransaction::where('supplier_id', $supplier->id)->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This supplier has purchases or account entries and cannot be deleted. Deactivate it instead.',
                ], 422);
            }

            $supplier->delete();

            return response()->json([
                'status' => true,
                'message' => 'Supplier deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Supplier not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete supplier.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
