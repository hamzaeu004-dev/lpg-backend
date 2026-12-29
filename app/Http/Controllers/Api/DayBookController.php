<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DayBook\ReviewDayBookRequest;
use App\Http\Requests\DayBook\SendDayBookRequest;
use App\Models\Branch;
use App\Models\DayBook;
use App\Services\DayBookService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Day Book: a branch closes the day (counts the cash and sends it to the main branch), the manager
 * approves it or sends it back for review. The main branch's own day is closed right there (no approval).
 * While a day is sent / approved / closed its money entries are locked.
 */
class DayBookController extends Controller
{
    public function __construct(private DayBookService $dayBook)
    {
    }

    /**
     * A manager who sits in the main branch checks the day books of every branch, so for these calls
     * the "own branch only" lock is lifted (in memory, for this request only; the user is not changed).
     */
    private function asHeadOffice(Request $request): void
    {
        $user = $request->user();

        if ($user->is_super_admin || ! $user->branch_id || (int) $user->branch_id !== Branch::mainId()
            || ! $user->hasPermission('day-book.approve')) {
            return;
        }

        $user->branch_id = null;
        $user->syncOriginalAttribute('branch_id');
        // user.branch put the manager's branch in the request; it must not filter the list
        $request->query->remove('branch_id');
        $request->request->remove('branch_id');
    }

    /**
     * One branch's day: live entries and totals, the day book (if sent) and earlier days not closed yet.
     * Query: branch_id (forced for branch users), date (default today)
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $filters = $request->validate([
                'branch_id' => 'required|exists:branches,id',
                'date' => 'nullable|date',
            ], [
                'branch_id.required' => 'Select a branch.',
            ]);

            $branchId = (int) $filters['branch_id'];
            $date = Carbon::parse($filters['date'] ?? now())->toDateString();

            $book = DayBook::with(['sender:id,name', 'reviewer:id,name'])
                ->where('branch_id', $branchId)
                ->whereDate('book_date', $date)
                ->first();

            $entries = $this->dayBook->entries($branchId, $date);

            return response()->json([
                'status' => true,
                'message' => 'Day book retrieved successfully.',
                'data' => [
                    'branch' => Branch::select('id', 'name', 'code', 'is_main')->find($branchId),
                    'date' => $date,
                    'book' => $book,
                    'summary' => $this->dayBook->summary($branchId, $date, $entries),
                    'entries' => $entries,
                    'unclosed_days' => $this->dayBook->unclosedDays($branchId, $date),
                ],
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to load the day book.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Close the day and send it to the main branch.
     * A day sent back for review can be sent again; a sent / approved day cannot.
     */
    public function send(SendDayBookRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $branchId = (int) $validated['branch_id'];
            $date = Carbon::parse($validated['date'])->toDateString();

            // The app runs in UTC, so allow "tomorrow" to cover the local date
            if ($date > now()->addDay()->toDateString()) {
                throw ValidationException::withMessages(['date' => 'A future day cannot be closed.']);
            }

            $book = DB::transaction(function () use ($validated, $branchId, $date, $request) {

                $book = DayBook::withoutGlobalScope('user_branch')
                    ->where('branch_id', $branchId)
                    ->whereDate('book_date', $date)
                    ->lockForUpdate()
                    ->first();

                if ($book && $book->status !== DayBook::STATUS_REVIEW) {
                    throw ValidationException::withMessages([
                        'date' => $book->status === DayBook::STATUS_APPROVED
                            ? 'This day book is already approved.'
                            : 'This day book is already sent to the main branch.',
                    ]);
                }

                $summary = $this->dayBook->summary($branchId, $date);
                $isMain = (bool) Branch::whereKey($branchId)->value('is_main');
                $counted = round((float) $validated['counted_cash'], 2);
                // kept_cash = next day's opening (can be 0). handed_over = the rest:
                // given to the main branch, or for the main branch itself taken out by the owner / bank.
                $kept = round((float) $validated['kept_cash'], 2);
                $handed = round((float) $validated['handed_over'], 2);
                $difference = round($counted - $summary['expected_cash'], 2);
                $reason = trim((string) ($validated['reason'] ?? ''));

                if (abs($handed + $kept - $counted) >= 0.01) {
                    throw ValidationException::withMessages([
                        'kept_cash' => 'Cash kept in the branch cannot be more than the counted cash (Rs '.number_format($counted, 2).').',
                    ]);
                }

                if (abs($difference) >= 0.01 && $reason === '') {
                    throw ValidationException::withMessages([
                        'reason' => 'Counted cash is Rs '.number_format(abs($difference), 2).' '.($difference < 0 ? 'short' : 'more')
                            .'. Write the reason.',
                    ]);
                }

                $book ??= new DayBook(['branch_id' => $branchId, 'book_date' => $date]);

                $book->fill($summary + [
                    'counted_cash' => $counted,
                    'difference' => $difference,
                    'handed_over' => $handed,
                    'kept_cash' => $kept,
                    'reason' => $reason !== '' ? $reason : null,
                    // Main branch: closed at once. Other branches: waiting for the manager.
                    'status' => $isMain ? DayBook::STATUS_APPROVED : DayBook::STATUS_SENT,
                    'sent_by' => $request->user()->id,
                    'sent_at' => now(),
                    'reviewed_by' => $isMain ? $request->user()->id : null,
                    'reviewed_at' => $isMain ? now() : null,
                    'review_note' => null,
                ]);
                $book->save();

                return $book;
            });

            return response()->json([
                'status' => true,
                'message' => $book->status === DayBook::STATUS_APPROVED ? 'Day closed.' : 'Day book closed and sent to the main branch.',
                'data' => ['book' => $book->load('branch:id,name')],
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to send the day book.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Day books for the manager. Query: status, branch_id, from, to. Latest first (max 100).
     */
    public function list(Request $request): JsonResponse
    {
        $this->asHeadOffice($request);

        try {
            $filters = $request->validate([
                'status' => 'nullable|in:sent,review,approved',
                'branch_id' => 'nullable|exists:branches,id',
                'from' => 'nullable|date',
                'to' => 'nullable|date',
            ]);

            // Only books sent by the branches (the main branch closes its own day, it is never "incoming")
            $mainId = Branch::mainId();
            $incoming = fn ($q) => $mainId ? $q->where('branch_id', '!=', $mainId) : $q;

            $books = $incoming(DayBook::with(['branch:id,name,code', 'sender:id,name', 'reviewer:id,name']))
                ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('book_date', '>=', $d))
                ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('book_date', '<=', $d))
                ->orderByDesc('book_date')
                ->orderByDesc('id')
                ->take(100)
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Day books retrieved successfully.',
                'data' => [
                    'books' => $books,
                    'counts' => [
                        'sent' => $incoming(DayBook::where('status', DayBook::STATUS_SENT))->count(),
                        'review' => $incoming(DayBook::where('status', DayBook::STATUS_REVIEW))->count(),
                    ],
                ],
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch day books.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** One day book with its entries */
    public function show(Request $request, $id): JsonResponse
    {
        $this->asHeadOffice($request);

        try {
            $book = DayBook::with(['branch:id,name,code', 'sender:id,name', 'reviewer:id,name'])->findOrFail($id);
            $date = $book->book_date->toDateString();

            return response()->json([
                'status' => true,
                'message' => 'Day book retrieved successfully.',
                'data' => [
                    'book' => $book,
                    'entries' => $this->dayBook->entries($book->branch_id, $date),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Day book not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch the day book.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Manager: the cash matched, the day is final.
     * The cash handed over becomes Cash in of the main branch for "date" (the manager's today),
     * or of the next open day when the main branch already closed that day.
     */
    public function approve(Request $request, $id): JsonResponse
    {
        // Outside try: an invalid date returns Laravel's normal 422 response.
        // The app runs in UTC, so allow "tomorrow" to cover the local date.
        $validated = $request->validate(['date' => 'nullable|date|before_or_equal:tomorrow']);
        $this->asHeadOffice($request);

        try {
            $book = DB::transaction(function () use ($validated, $request, $id) {
                $book = DayBook::lockForUpdate()->findOrFail($id);

                if ($book->status !== DayBook::STATUS_SENT) {
                    throw ValidationException::withMessages([
                        'status' => 'Only a day book waiting for approval can be approved.',
                    ]);
                }

                $mainId = Branch::mainId();
                $receives = $mainId && $mainId !== (int) $book->branch_id && (float) $book->handed_over > 0;

                $book->update([
                    'status' => DayBook::STATUS_APPROVED,
                    'received_on' => $receives
                        ? $this->dayBook->nextOpenDay($mainId, Carbon::parse($validated['date'] ?? now())->toDateString())
                        : null,
                    'reviewed_by' => $request->user()->id,
                    'reviewed_at' => now(),
                    'review_note' => null,
                ]);

                return $book;
            });

            return response()->json([
                'status' => true,
                'message' => $book->received_on
                    ? 'Day book approved. Rs '.number_format((float) $book->handed_over).' added to the main branch Cash in of '.$book->received_on->format('d M').'.'
                    : 'Day book approved.',
                'data' => ['book' => $book->load(['branch:id,name', 'reviewer:id,name'])],
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Day book not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to approve the day book.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Manager: the cash does not match, send it back to the branch with a note (the day opens again) */
    public function review(ReviewDayBookRequest $request, $id): JsonResponse
    {
        $this->asHeadOffice($request);

        try {
            $book = DayBook::findOrFail($id);

            if ($book->status === DayBook::STATUS_REVIEW) {
                return response()->json([
                    'status' => false,
                    'message' => 'This day book is already sent back for review.',
                ], 422);
            }

            // Its cash is already counted in a closed main branch day: that day must be opened first
            $mainId = Branch::mainId();
            if ($book->received_on && $mainId && $this->dayBook->isClosed($mainId, $book->received_on->toDateString())) {
                return response()->json([
                    'status' => false,
                    'message' => 'The cash of this day book is counted in the main branch day of '.$book->received_on->format('d M Y')
                        .', which is closed. Reopen that day first.',
                ], 422);
            }

            $book->update([
                'status' => DayBook::STATUS_REVIEW,
                'received_on' => null, // the cash leaves the main branch Cash in until approved again
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $request->validated()['review_note'],
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Day book sent back to the branch for review.',
                'data' => ['book' => $book->load(['branch:id,name', 'reviewer:id,name'])],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Day book not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to send the day book back.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Open a closed main branch day again (to fix an entry); it has to be closed again after */
    public function reopen($id): JsonResponse
    {
        try {
            $book = DayBook::with('branch:id,is_main')->findOrFail($id);

            if (! $book->branch?->is_main) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only the main branch day can be reopened. Send a branch day book back for review instead.',
                ], 422);
            }

            $book->delete();

            return response()->json([
                'status' => true,
                'message' => 'Day opened again. Close it again after the changes.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Day book not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to reopen the day.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Bell notifications: the manager sees day books waiting for approval,
     * the branch user sees day books sent back for review.
     */
    public function notifications(Request $request): JsonResponse
    {
        $this->asHeadOffice($request);

        try {
            $user = $request->user();
            $approver = $user->hasPermission('day-book.approve');

            $books = DayBook::with(['branch:id,name', 'reviewer:id,name'])
                ->where('status', $approver ? DayBook::STATUS_SENT : DayBook::STATUS_REVIEW)
                ->orderByDesc('sent_at')
                ->orderByDesc('id')
                ->take(20)
                ->get()
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'status' => $b->status,
                    'branch' => $b->branch?->name,
                    'date' => $b->book_date->toDateString(),
                    'title' => $approver
                        ? ($b->branch?->name.' sent the day book of '.$b->book_date->format('d M'))
                        : ('Day book of '.$b->book_date->format('d M').' sent back for review'),
                    'message' => $approver
                        ? ('Counted Rs '.number_format((float) $b->counted_cash).((float) $b->difference != 0 ? ' · difference Rs '.number_format((float) $b->difference) : ' · matched'))
                        : ($b->review_note ?? ''),
                    'at' => ($approver ? $b->sent_at : $b->reviewed_at)?->toIso8601String(),
                ]);

            return response()->json([
                'status' => true,
                'message' => 'Notifications retrieved successfully.',
                'data' => ['notifications' => $books],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch notifications.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
