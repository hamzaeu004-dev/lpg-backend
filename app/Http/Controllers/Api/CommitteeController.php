<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Committee\CommitteeMoneyRequest;
use App\Http\Requests\Committee\SaveCommitteeRequest;
use App\Models\Committee;
use App\Models\CommitteeMember;
use App\Models\CommitteePayment;
use App\Services\CommitteeService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Committees of the owner: members pay an installment every month or every day, and the parchi decides who takes the pot.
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
            $committees = Committee::with('members.payments')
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
            $committee = Committee::with('members.payments')->findOrFail($id);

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

                foreach ($request->validated('members') as $member) {
                    $committee->members()->create([
                        'name' => $member['name'],
                        'phone' => $member['phone'] ?? null,
                        'turn' => $member['turn'],
                    ]);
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
     * Before the first money: everything can change.
     * After it: only names, phones, the note, and the turns of members who did not take the pot yet.
     */
    public function update(SaveCommitteeRequest $request, $id): JsonResponse
    {
        try {
            DB::transaction(function () use ($request, $id) {
                $committee = Committee::lockForUpdate()->findOrFail($id);
                $old = $committee->members()->lockForUpdate()->get()->keyBy('id');
                $rows = collect($request->validated('members'));
                $keptIds = $rows->pluck('id')->filter()->all();

                if (array_diff($keptIds, $old->keys()->all())) {
                    throw ValidationException::withMessages(['members' => 'A member of this list is not in this committee. Please open it again.']);
                }

                $data = $request->committeeData();
                if ($committee->hasStarted()) {
                    $sameMembers = count($keptIds) === $rows->count() && count($keptIds) === $old->count();
                    if (! $sameMembers
                        || (float) $data['installment_amount'] !== (float) $committee->installment_amount
                        || (int) $data['round_days'] !== (int) $committee->round_days
                        || $data['start_date'] !== $committee->start_date->toDateString()) {
                        throw ValidationException::withMessages([
                            'members' => 'This committee has started: only names, phone numbers and the note can change.',
                        ]);
                    }

                    foreach ($rows as $row) {
                        $member = $old[$row['id']];
                        if ($member->paid_out_on && $member->turn !== (int) $row['turn']) {
                            throw ValidationException::withMessages(['members' => "{$member->name} has already taken the pot, so this turn cannot change."]);
                        }
                    }
                }

                $committee->update($data);
                $committee->members()->whereNotIn('id', $keptIds)->delete();
                foreach ($rows as $row) {
                    $committee->members()->updateOrCreate(['id' => $row['id'] ?? null], [
                        'name' => $row['name'],
                        'phone' => $row['phone'] ?? null,
                        'turn' => $row['turn'],
                    ]);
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
    public function destroy($id): JsonResponse
    {
        try {
            DB::transaction(function () use ($id) {
                $committee = Committee::lockForUpdate()->findOrFail($id);
                if ($committee->hasStarted()) {
                    throw ValidationException::withMessages([
                        'committee' => 'This committee has payments. Delete its payments first.',
                    ]);
                }
                $committee->delete(); // its members go with it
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
                $remaining = round($this->committees->pot($member->committee) - (float) $member->payments()->sum('amount'), 2);

                if (round((float) $request->validated('amount'), 2) > $remaining) {
                    throw ValidationException::withMessages([
                        'amount' => $remaining > 0
                            ? 'Only Rs '.number_format($remaining).' is left for this member until the committee ends.'
                            : 'This member has already paid every installment.',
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

    /**
     * Give the whole pot to the member whose name came out in the draw (parchi).
     * One pot per round and once per share. The member must have paid everything up to today. The member gets the turn of that round;
     * whoever had it takes the member's old turn.
     */
    public function payOut(CommitteeMoneyRequest $request, $memberId): JsonResponse
    {
        try {
            $member = DB::transaction(function () use ($request, $memberId) {
                // The committee is locked, so two pots cannot be given for the same round
                $committee = Committee::lockForUpdate()->findOrFail(CommitteeMember::findOrFail($memberId)->committee_id);
                $member = $committee->members->find($memberId);
                $round = $this->committees->potRound($committee);

                if ($member->paid_out_on) {
                    throw ValidationException::withMessages(['member' => "{$member->name} has already taken the pot."]);
                }
                if (! $round) {
                    throw ValidationException::withMessages([
                        'member' => 'No pot can be given now. The next one is on '.$this->committees->nextPotDate($committee)?->format('j M Y').'.',
                    ]);
                }

                $due = $this->committees->dueNow($committee, $member);
                if ($due > 0) {
                    throw ValidationException::withMessages([
                        'member' => "{$member->name} is short by Rs ".number_format($due).'. Collect it first, then give the pot.',
                    ]);
                }

                $committee->members->firstWhere('turn', $round)->update(['turn' => $member->turn]);

                $member->update([
                    'turn' => $round,
                    'paid_out_on' => $request->validated('date'),
                    'paid_out_amount' => $this->committees->pot($committee),
                    'paid_out_method' => $request->validated('payment_method'),
                    'paid_out_note' => $request->validated('note'),
                ]);

                return $member;
            });

            return response()->json([
                'status' => true,
                'message' => "Pot given to {$member->name}.",
            ], 200);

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
                'message' => 'Unable to save the pot.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** The pot was marked as given by mistake */
    public function undoPayOut($memberId): JsonResponse
    {
        try {
            CommitteeMember::whereNotNull('paid_out_on')->findOrFail($memberId)->update([
                'paid_out_on' => null,
                'paid_out_amount' => null,
                'paid_out_method' => null,
                'paid_out_note' => null,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'The pot is marked as not given.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'This member has not taken the pot.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to change the pot.',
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
}
