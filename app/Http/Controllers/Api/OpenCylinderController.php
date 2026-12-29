<?php

namespace App\Http\Controllers\Api;

use App\Models\Stock;
use App\Http\Controllers\Controller;
use App\Models\OpenCylinder;
use App\Services\OpenCylinderService;
use App\Services\StockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shop cylinders opened to sell loose gas.
 */
class OpenCylinderController extends Controller
{
    public function __construct(
        private OpenCylinderService $openCylinders,
        private StockService $stock,
    ) {
    }

    /**
     * /api/open-cylinders?branch_id=4&status=open   (status: open (default) | empty | all)
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'status' => 'nullable|in:open,empty,all',
        ]);

        try {
            $status = $filters['status'] ?? 'open';

            $cylinders = OpenCylinder::with(['branch:id,name,code', 'cylinderSize:id,name,weight'])
                ->withCount('allocations')
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($status !== 'all', fn ($q) => $q->where('status', $status))
                ->orderByRaw("status = 'open' DESC")
                ->orderBy('opened_on')
                ->orderBy('id')
                ->limit(200)
                ->get()
                ->each(fn ($c) => $c->setAttribute('sold_kg', round((float) $c->total_kg - (float) $c->remaining_kg, 3)));

            return response()->json([
                'status' => true,
                'message' => 'Open cylinders retrieved successfully.',
                'data' => [
                    'cylinders' => $cylinders,
                    // Gas still available for loose sale (open cylinders only)
                    'available_kg' => round($cylinders->where('status', OpenCylinder::STATUS_OPEN)->sum(fn ($c) => max((float) $c->remaining_kg, 0)), 3),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch open cylinders.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Open a cylinder: 1 filled cylinder leaves stock */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'cylinder_size_id' => 'required|exists:cylinder_sizes,id',
            'regulator_number' => 'required|integer|in:'.implode(',', Stock::REGULATORS),
            'opened_on' => 'required|date',
            'description' => 'nullable|string|max:255',
        ]);

        try {
            $cylinder = DB::transaction(fn () => $this->openCylinders->open(
                (int) $validated['branch_id'],
                (int) $validated['cylinder_size_id'],
                (int) $validated['regulator_number'],
                $validated['opened_on'],
                $validated['description'] ?? null,
            ));

            return response()->json([
                'status' => true,
                'message' => 'Cylinder opened for loose gas.',
                'data' => $cylinder->load(['branch:id,name,code', 'cylinderSize:id,name,weight']),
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
                'message' => 'Unable to open the cylinder.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Close by hand (a little gas left that cannot be sold): goes to stock as empty */
    public function markEmpty($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {
                $cylinder = OpenCylinder::lockForUpdate()->findOrFail($id);
                $this->openCylinders->markEmpty($cylinder, now()->toDateString());
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinder marked empty and added to empty stock.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Open cylinder not found.',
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
                'message' => 'Unable to mark the cylinder empty.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Undo a cylinder opened by mistake: only if no gas was sold from it. It goes back to filled stock. */
    public function destroy($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {
                $cylinder = OpenCylinder::lockForUpdate()->findOrFail($id);

                if ($cylinder->allocations()->exists()) {
                    throw ValidationException::withMessages([
                        'cylinder' => 'Gas was already sold from this cylinder, so it cannot be removed. Mark it empty when it is finished.',
                    ]);
                }

                if ($cylinder->status === OpenCylinder::STATUS_EMPTY) {
                    // It was closed without any sale: take the empty back out of stock
                    $this->stock->adjust($cylinder->branch_id, $cylinder->cylinder_size_id, $cylinder->regulator_number, filledChange: 0, emptyChange: -1);
                }

                // The untouched cylinder goes back to filled stock
                $this->stock->adjust($cylinder->branch_id, $cylinder->cylinder_size_id, $cylinder->regulator_number, filledChange: +1, emptyChange: 0);
                $cylinder->delete();
            });

            return response()->json([
                'status' => true,
                'message' => 'Open cylinder removed and returned to filled stock.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Open cylinder not found.',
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
                'message' => 'Unable to remove the open cylinder.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
