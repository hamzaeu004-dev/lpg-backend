<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CylinderReturn\StoreCylinderReturnRequest;
use App\Models\CylinderReturn;
use App\Services\CustomerLedgerService;
use App\Services\StockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Customer returns empty cylinders that were pending from earlier sales.
 * Stock: empty + quantity in the receiving branch. Pending: - quantity.
 */
class CylinderReturnController extends Controller
{
    public function __construct(
        private StockService $stockService,
        private CustomerLedgerService $ledger,
    ) {
    }

    /**
     * Optional filters: customer_id, branch_id, from, to
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'branch_id' => 'nullable|exists:branches,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $returns = CylinderReturn::with(['customer:id,name,type,phone', 'branch:id,name,code', 'cylinderSize:id,name,weight'])
                ->when($filters['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('return_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('return_date', '<=', $date))
                ->orderByDesc('return_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Cylinder returns retrieved successfully.',
                'data' => [
                    'returns' => $returns,
                    'total_quantity' => $returns->sum('quantity'),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cylinder returns.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreCylinderReturnRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $return = DB::transaction(function () use ($validated) {

                $this->ledger->lockCustomer($validated['customer_id']);

                // Cannot return more empties than the customer has pending for this size + regulator
                $pending = $this->ledger->pendingFor(
                    $validated['customer_id'],
                    $validated['cylinder_size_id'],
                    $validated['regulator_number']
                );

                if ($validated['quantity'] > $pending) {
                    throw ValidationException::withMessages([
                        'quantity' => "The customer has only {$pending} pending empty cylinder(s) of this weight and regulator.",
                    ]);
                }

                $return = CylinderReturn::create($validated);

                // Stock of the receiving branch: empty + quantity
                $this->stockService->adjust(
                    $validated['branch_id'],
                    $validated['cylinder_size_id'],
                    $validated['regulator_number'],
                    filledChange: 0,
                    emptyChange: $validated['quantity']
                );

                return $return;
            });

            return response()->json([
                'status' => true,
                'message' => 'Empty cylinders returned successfully.',
                'data' => [
                    'return' => $return->load(['customer:id,name,type,phone', 'branch:id,name,code', 'cylinderSize:id,name,weight']),
                    'pending_cylinders' => $this->ledger->pendingCylinders($return->customer_id),
                ],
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
                'message' => 'Unable to save cylinder return.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $customerId = DB::transaction(function () use ($id) {

                $return = CylinderReturn::lockForUpdate()->findOrFail($id);
                $this->ledger->lockCustomer($return->customer_id);

                // Take the empties back out of stock (422 if they were already sent to the plant)
                $this->stockService->adjust(
                    $return->branch_id,
                    $return->cylinder_size_id,
                    $return->regulator_number,
                    filledChange: 0,
                    emptyChange: -$return->quantity
                );

                $return->delete();

                return $return->customer_id;
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder return deleted successfully.',
                'data' => [
                    'pending_cylinders' => $this->ledger->pendingCylinders($customerId),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cylinder return not found.',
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
                'message' => 'Unable to delete cylinder return.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
