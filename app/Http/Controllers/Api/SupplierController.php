<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Suppliers\StoreSupplierRequest;
use App\Http\Requests\Suppliers\UpdateSupplierRequest;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierTransaction;
use App\Services\SupplierLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SupplierController extends Controller
{
    public function __construct(private SupplierLedgerService $ledger)
    {
    }

    // All suppliers, each with "balance" = amount we still owe them
    public function index(): JsonResponse
    {
        try {
            $suppliers = Supplier::query()
                ->withSum(['transactions as total_debit' => fn ($q) => $q->where('type', 'debit')], 'amount')
                ->withSum(['transactions as total_credit' => fn ($q) => $q->where('type', 'credit')], 'amount')
                ->withSum(['transactions as opening_balance' => fn ($q) => $q->where('is_opening', true)], 'amount')
                ->latest()
                ->get()
                ->each(function ($supplier) {
                    $supplier->setAttribute('balance', round((float) $supplier->total_debit - (float) $supplier->total_credit, 2));
                    $supplier->opening_balance = round((float) $supplier->opening_balance, 2);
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
            // Old dues are a ledger entry, not a supplier column
            $data = $request->validated();
            $opening = round((float) ($data['opening_balance'] ?? 0), 2);
            unset($data['opening_balance']);

            $supplier = DB::transaction(function () use ($data, $opening) {
                $supplier = Supplier::create($data);
                $this->setOpeningBalance($supplier, $opening);

                return $supplier;
            });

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
            $data = $request->validated();
            $hasOpening = array_key_exists('opening_balance', $data);
            $opening = round((float) ($data['opening_balance'] ?? 0), 2);
            unset($data['opening_balance']);

            $supplier = DB::transaction(function () use ($id, $data, $hasOpening, $opening) {
                $supplier = Supplier::findOrFail($id);
                $supplier->update($data);

                if ($hasOpening) {
                    $this->ledger->lockSupplier($supplier->id);
                    $this->setOpeningBalance($supplier, $opening);
                    // Lowering it must not leave us in advance
                    $this->ledger->ensureNotNegative($supplier->id, 'opening_balance');
                }

                return $supplier;
            });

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

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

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

    /**
     * Old dues from before the software: one debit row (is_opening) in the supplier ledger.
     * 0 removes it. Call inside a DB transaction.
     */
    private function setOpeningBalance(Supplier $supplier, float $amount): void
    {
        if ($amount <= 0) {
            SupplierTransaction::where('supplier_id', $supplier->id)->where('is_opening', true)->delete();

            return;
        }

        SupplierTransaction::updateOrCreate(
            ['supplier_id' => $supplier->id, 'is_opening' => true],
            [
                'type' => 'debit',
                'amount' => $amount,
                'transaction_date' => $supplier->created_at?->toDateString() ?? now()->toDateString(),
                'description' => 'Opening balance (old dues)',
            ]
        );
    }
}
