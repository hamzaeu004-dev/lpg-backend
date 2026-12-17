<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Stock\StoreStockTransferRequest;
use App\Models\Branch;
use App\Models\Stock;
use App\Models\StockTransfer;
use App\Services\StockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cylinder transfer between branches: one branch sends, the other confirms.
 * A branch user sees transfers from or to their branch; the owner sees all.
 */
class StockTransferController extends Controller
{
    private const WITH = ['fromBranch:id,name', 'toBranch:id,name', 'items.cylinderSize:id,name,weight', 'creator:id,name', 'closer:id,name'];

    public function __construct(private StockService $stockService)
    {
    }

    /**
     * Newest first. Optional: branch_id (from or to), waiting=1 (only those this user can receive now).
     * Also returns the active branches, because a branch user cannot load the branch list.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'waiting' => 'nullable|boolean',
        ]);

        try {
            $branchId = $filters['branch_id'] ?? null;
            $waiting = $request->boolean('waiting');

            $transfers = StockTransfer::with(self::WITH)
                ->when($waiting, fn ($q) => $q->where('status', StockTransfer::STATUS_SENT))
                ->when($branchId && $waiting, fn ($q) => $q->where('to_branch_id', $branchId))
                ->when($branchId && ! $waiting, fn ($q) => $q->where(
                    fn ($w) => $w->where('from_branch_id', $branchId)->orWhere('to_branch_id', $branchId)
                ))
                ->orderByRaw("status = 'sent' desc")
                ->orderByDesc('id')
                ->take(300)
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Transfers retrieved successfully.',
                'data' => [
                    'transfers' => $transfers,
                    'branches' => Branch::where('status', true)->orderBy('id')->get(['id', 'name']),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch transfers.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Send cylinders: they leave the sender's stock now */
    public function store(StoreStockTransferRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();

            $transfer = DB::transaction(function () use ($validated, $request) {
                $transfer = StockTransfer::create([
                    'from_branch_id' => $validated['branch_id'],
                    'to_branch_id' => $validated['to_branch_id'],
                    'note' => $validated['note'] ?? null,
                    'status' => StockTransfer::STATUS_SENT,
                    'created_by' => $request->user()->id,
                ]);

                $transfer->items()->createMany($validated['items']);

                // One item without enough stock stops the whole transfer
                $this->moveStock($transfer, $transfer->from_branch_id, -1);

                return $transfer;
            });

            return response()->json([
                'status' => true,
                'message' => 'Cylinders sent. The other branch must press Received.',
                'data' => $transfer->load(self::WITH),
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
                'message' => 'Unable to send the cylinders.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Receive or reject (receiving branch), or cancel (sending branch). The route sets "status".
     * Received: cylinders go into the receiver's stock. Otherwise they go back to the sender.
     */
    public function close(Request $request): JsonResponse
    {
        try {
            $status = $request->route('status');
            $ownColumn = $status === StockTransfer::STATUS_CANCELLED ? 'from_branch_id' : 'to_branch_id';

            $transfer = DB::transaction(function () use ($status, $ownColumn, $request) {
                $transfer = StockTransfer::when(Stock::lockedBranchId(), fn ($q, $id) => $q->where($ownColumn, $id))
                    ->lockForUpdate()
                    ->findOrFail($request->route('id'));

                if ($transfer->status !== StockTransfer::STATUS_SENT) {
                    throw ValidationException::withMessages(['status' => 'This transfer is already '.$transfer->status.'.']);
                }

                $transfer->update(['status' => $status, 'closed_by' => $request->user()->id, 'closed_at' => now()]);

                $branchId = $status === StockTransfer::STATUS_RECEIVED ? $transfer->to_branch_id : $transfer->from_branch_id;
                $this->moveStock($transfer, $branchId, 1);

                return $transfer;
            });

            return response()->json([
                'status' => true,
                'message' => 'Transfer '.$status.'.',
                'data' => $transfer->load(self::WITH),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Transfer not found.',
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
                'message' => 'Unable to update the transfer.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Put all cylinders of the transfer into a branch's stock (direction 1) or take them out (-1) */
    private function moveStock(StockTransfer $transfer, int $branchId, int $direction): void
    {
        // Same order every time (avoids deadlocks)
        $items = $transfer->items()->orderBy('cylinder_size_id')->orderBy('regulator_number')->get();

        foreach ($items as $item) {
            $change = $direction * $item->quantity;
            $filled = $item->condition === 'filled';

            $this->stockService->adjust($branchId, $item->cylinder_size_id, $item->regulator_number,
                filledChange: $filled ? $change : 0, emptyChange: $filled ? 0 : $change);
        }
    }
}
