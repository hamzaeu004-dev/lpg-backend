<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CashEntry\SaveCashEntryRequest;
use App\Models\Branch;
use App\Models\CashEntry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cash In / Out: cash from / to a person, home or the bank, and cash moved between branches.
 * It only changes the Day Book cash; it is not a sale or an expense.
 */
class CashEntryController extends Controller
{
    /**
     * Entries, totals and what is still owed to / by each person.
     * Optional filters: branch_id (forced for branch users), from, to.
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $branchId = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;
            $locked = CashEntry::lockedBranchId();

            $entries = CashEntry::touchingBranch($branchId)
                ->with(['branch:id,name', 'toBranch:id,name', 'creator:id,name'])
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('entry_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('entry_date', '<=', $date))
                ->orderByDesc('entry_date')
                ->orderByDesc('id')
                ->get()
                // A branch user may change only what their own branch entered, not cash received from another branch
                ->each(fn ($e) => $e->setAttribute('can_change', ! $locked || (int) $e->branch_id === $locked));

            // Every entry with a person, whatever the dates: in - out (plus = we have to give it back)
            $people = CashEntry::touchingBranch($branchId)
                ->where('party', CashEntry::PARTY_PERSON)
                ->orderBy('id')
                ->get(['person_name', 'kind', 'amount'])
                ->groupBy(fn ($e) => mb_strtolower($e->person_name))
                ->map(function ($rows) {
                    $in = round($rows->where('kind', CashEntry::KIND_IN)->sum('amount'), 2);
                    $out = round($rows->where('kind', CashEntry::KIND_OUT)->sum('amount'), 2);

                    return [
                        'name' => $rows->first()->person_name,
                        'received' => $in,
                        'given' => $out,
                        'balance' => round($in - $out, 2),
                    ];
                })
                ->sortByDesc(fn ($p) => abs($p['balance']))
                ->values();

            return response()->json([
                'status' => true,
                'message' => 'Cash entries retrieved successfully.',
                'data' => [
                    'entries' => $entries,
                    'summary' => [
                        'total_in' => round($entries->where('kind', CashEntry::KIND_IN)->sum('amount'), 2),
                        'total_out' => round($entries->where('kind', CashEntry::KIND_OUT)->sum('amount'), 2),
                        'total_transfer' => round($entries->where('kind', CashEntry::KIND_TRANSFER)->sum('amount'), 2),
                    ],
                    'people' => $people,
                    // All active branches: a branch user's own list has only their branch
                    'branches' => Branch::where('status', true)->orderBy('id')->get(['id', 'name']),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch cash entries.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(SaveCashEntryRequest $request): JsonResponse
    {
        try {
            $entry = CashEntry::create($request->entryData() + ['created_by' => $request->user()->id]);

            return response()->json([
                'status' => true,
                'message' => 'Cash entry saved.',
                'data' => $entry->load(['branch:id,name', 'toBranch:id,name']),
            ], 201);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save the cash entry.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(SaveCashEntryRequest $request, $id): JsonResponse
    {
        try {
            $entry = CashEntry::findOrFail($id);
            $entry->update($request->entryData());

            return response()->json([
                'status' => true,
                'message' => 'Cash entry updated.',
                'data' => $entry->load(['branch:id,name', 'toBranch:id,name']),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cash entry not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update the cash entry.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            CashEntry::findOrFail($id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Cash entry deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Cash entry not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the cash entry.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
