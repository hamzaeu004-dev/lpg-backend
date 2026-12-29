<?php

namespace App\Http\Controllers\Api;

use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\Committee\CommitteeMoneyRequest;
use App\Http\Requests\Committee\SaveCommitteeRequest;
use App\Models\Committee;
use App\Models\CommitteeMember;
use App\Models\CommitteePayment;
use App\Models\CommitteePayout;
use App\Services\CommitteeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Committees of the owner: every member pays an own installment (monthly or daily) and gets the own share back.
 * Separate from the shop: nothing here goes into the Day Book, sales or expenses.
 */
class CommitteeController extends Controller
{
    public function __construct(private CommitteeService $committees)
    {
    }

    public function index(): JsonResponse
    {
        try {
            $committees = Committee::with('members.payments', 'members.payouts')
                ->latest('id')
                ->get()
                ->map(fn ($c) => $this->committees->details($c));

            return response()->json([
                'status' => true,
                'message' => 'Committees retrieved successfully.',
                'data' => $committees,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch committees.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** One committee with every payment, newest first */
    public function show($id): JsonResponse
    {
        try {
            $committee = Committee::with('members.payments', 'members.payouts')->findOrFail($id);

            $payments = CommitteePayment::with('creator:id,name')
                ->whereIn('committee_member_id', $committee->members->pluck('id'))
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Committee retrieved successfully.',
                'data' => $this->committees->details($committee) + ['payments' => $payments],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Committee not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch the committee.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(SaveCommitteeRequest $request): JsonResponse
    {
        try {
            $committee = DB::transaction(function () use ($request) {
                $committee = Committee::create($request->committeeData() + ['created_by' => $request->user()->id]);

                foreach (array_values($request->validated('members')) as $i => $member) {
                    $committee->members()->create($this->memberData($member, $i));
                }

                return $committee;
            });

            return response()->json([
                'status' => true,
                'message' => 'Committee saved.',
                'data' => ['id' => $committee->id],
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save the committee.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Members can be added at any time. After the first money the days, start and rounds are fixed, and so is
     * the installment of a member with money. A member with money cannot be removed.
     */
    public function update(SaveCommitteeRequest $request, $id): JsonResponse
    {
        try {
            DB::transaction(function () use ($request, $id) {
                $committee = Committee::lockForUpdate()->findOrFail($id);
                $old = $committee->members()->lockForUpdate()->get()->keyBy('id');
                $rows = collect($request->validated('members'))->values();
                $keptIds = $rows->pluck('id')->filter()->all();

                if (array_diff($keptIds, $old->keys()->all())) {
                    throw ValidationException::withMessages(['members' => 'A member of this list is not in this committee. Please open it again.']);
                }

                $data = $request->committeeData();
                if ($committee->hasStarted()
                    && ((int) $data['round_days'] !== (int) $committee->round_days
                        || (int) $data['total_rounds'] !== $this->committees->rounds($committee)
                        || $data['start_date'] !== $committee->start_date->toDateString())) {
                    throw ValidationException::withMessages([
                        'members' => 'This committee has started: the days, start date and number of committees cannot change.',
                    ]);
                }

                foreach ($old->filter->hasMoney() as $member) {
                    $row = $rows->firstWhere('id', $member->id);
                    if (! $row) {
                        throw ValidationException::withMessages(['members' => "{$member->name} has money in this committee and cannot be removed."]);
                    }
                    if ((float) $row['installment_amount'] !== $this->committees->installment($committee, $member)) {
                        throw ValidationException::withMessages(['members' => "{$member->name} has money in this committee, so the installment cannot change."]);
                    }
                }

                $committee->update($data);
                $committee->members()->whereNotIn('id', $keptIds)->get()->each->delete();
                foreach ($rows as $i => $row) {
                    $committee->members()->updateOrCreate(['id' => $row['id'] ?? null], $this->memberData($row, $i));
                }
            });

            return response()->json([
                'status' => true,
                'message' => 'Committee updated.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Committee not found.',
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
                'message' => 'Unable to update the committee.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Only a committee without any money can be deleted */
    public function destroy(Request $request, $id): JsonResponse
    {
        try {
            DB::transaction(function () use ($request, $id) {
                $committee = Committee::lockForUpdate()->findOrFail($id);
                // A committee with money in it goes only when its name is typed to confirm
                if ($committee->hasStarted() && trim((string) $request->input('confirm_name')) !== trim($committee->name)) {
                    throw ValidationException::withMessages([
                        'committee' => 'This committee has payments. Type its name exactly to delete it.',
                    ]);
                }
                foreach ($committee->members as $member) {
                    // One by one, so the Recycle Bin keeps a copy of each
                    $member->payments->each->delete();
                    $member->payouts->each->delete();
                    $member->delete();
                }
                $committee->delete();
            });

            return response()->json([
                'status' => true,
                'message' => 'Committee deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Committee not found.',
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
                'message' => 'Unable to delete the committee.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Installment received from a member */
    public function collect(CommitteeMoneyRequest $request, $memberId): JsonResponse
    {
        try {
            $payment = DB::transaction(function () use ($request, $memberId) {
                // Locked, so two requests at once cannot take more than the member owes
                $member = CommitteeMember::lockForUpdate()->findOrFail($memberId);
                $remaining = round($this->committees->share($member->committee, $member) - (float) $member->payments()->sum('amount'), 2);

                if (round((float) $request->validated('amount'), 2) > $remaining) {
                    throw ValidationException::withMessages([
                        'amount' => $remaining > 0
                            ? 'Only Rs '.number_format($remaining).' is left for this member until the committee ends.'
                            : 'This member has already paid every installment.',
                    ]);
                }

                // One qist a day. A second one on the same date is only for a short amount, or a lump sum asked for as one.
                if (! $request->boolean('advance')
                    && $member->payments()->whereDate('payment_date', $request->validated('date'))->exists()
                    && $this->committees->dueNow($member->committee, $member) <= 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'Qist of this date is already received from this member and nothing is short.',
                    ]);
                }

                return $member->payments()->create([
                    'amount' => $request->validated('amount'),
                    'payment_date' => $request->validated('date'),
                    'payment_method' => $request->validated('payment_method'),
                    'note' => $request->validated('note'),
                    'created_by' => $request->user()->id,
                ]);
            });

            return response()->json([
                'status' => true,
                'message' => 'Installment saved.',
                'data' => $payment,
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Member not found.',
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
                'message' => 'Unable to save the installment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Tick sheet of one date (?date=Y-m-d, default today) */
    public function sheet(Request $request, $id): JsonResponse
    {
        // Outside try: a wrong date returns Laravel's normal 422 response
        $data = $request->validate(['date' => 'nullable|date_format:Y-m-d']);

        try {
            $committee = Committee::with('members.payments')->findOrFail($id);
            $date = $data['date'] ?? CommitteeService::today()->toDateString();

            return response()->json([
                'status' => true,
                'message' => 'Sheet retrieved successfully.',
                'data' => ['date' => $date, 'members' => (object) $this->committees->sheet($committee, Carbon::parse($date))],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Committee not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch the sheet.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Save all ticked members at once: each pays what is left of that day's (or month's) qist */
    public function collectMany(Request $request, $id): JsonResponse
    {
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:'.CommitteeService::today()->toDateString(),
            'payment_method' => ['required', Rule::in(CommitteePayment::PAYMENT_METHODS)],
            'member_ids' => 'required|array|min:1',
            'member_ids.*' => 'integer|distinct',
        ]);

        try {
            $saved = DB::transaction(function () use ($request, $data, $id) {
                $committee = Committee::findOrFail($id);
                // Locked, so the same tick saved twice at once is taken only one time
                $committee->setRelation('members', $committee->members()->lockForUpdate()->get()->load('payments'));
                $sheet = $this->committees->sheet($committee, Carbon::parse($data['date']));
                $saved = [];

                foreach ($committee->members->whereIn('id', $data['member_ids']) as $member) {
                    $due = $sheet[$member->id]['due'] ?? 0;
                    if ($due <= 0) {
                        continue;
                    }
                    $saved[] = $member->payments()->create([
                        'amount' => $due,
                        'payment_date' => $data['date'],
                        'payment_method' => $data['payment_method'],
                        'created_by' => $request->user()->id,
                    ]);
                }

                if (! $saved) {
                    throw ValidationException::withMessages(['member_ids' => 'Nothing to save: the ticked members have already paid for this date.']);
                }

                return $saved;
            });

            return response()->json([
                'status' => true,
                'message' => count($saved).' qist saved, Rs '.number_format(collect($saved)->sum('amount')).'.',
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Committee not found.',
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
                'message' => 'Unable to save the ticked qist.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Give committee money to a member: the whole share or a part of it. There is no fixed turn.
     * A member who is short can get it too; the short amount stays in their ledger to be adjusted.
     */
    public function payOut(CommitteeMoneyRequest $request, $memberId): JsonResponse
    {
        try {
            $member = DB::transaction(function () use ($request, $memberId) {
                // Locked, so two requests at once cannot give more than the share
                $member = CommitteeMember::lockForUpdate()->findOrFail($memberId);
                $committee = $member->committee;

                $left = round($this->committees->share($committee, $member) - (float) $member->payouts()->sum('amount'), 2);
                if (round((float) $request->validated('amount'), 2) > $left) {
                    throw ValidationException::withMessages([
                        'amount' => $left > 0 ? 'Only Rs '.number_format($left).' is left to give to this member.' : 'This member already got the whole committee.',
                    ]);
                }

                $member->payouts()->create([
                    'round' => $this->committees->openRounds($committee) ?: null,
                    'amount' => $request->validated('amount'),
                    'paid_on' => $request->validated('date'),
                    'payment_method' => $request->validated('payment_method'),
                    'note' => $request->validated('note'),
                    'created_by' => $request->user()->id,
                ]);

                return $member;
            });

            return response()->json([
                'status' => true,
                'message' => "Committee given to {$member->name}.",
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Member not found.',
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
                'message' => 'Unable to save the committee money.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Committee money was saved as given by mistake */
    public function undoPayOut($payoutId): JsonResponse
    {
        try {
            CommitteePayout::findOrFail($payoutId)->delete();

            return response()->json([
                'status' => true,
                'message' => 'The given money is removed.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Entry not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to remove it.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function deletePayment($paymentId): JsonResponse
    {
        try {
            CommitteePayment::findOrFail($paymentId)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Installment deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Installment not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the installment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function memberData(array $row, int $index): array
    {
        return [
            'name' => $row['name'],
            'phone' => $row['phone'] ?? null,
            'installment_amount' => $row['installment_amount'],
            'turn' => $index + 1,
        ];
    }
}
