<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OwnerLedgerEntry;
use App\Models\OwnerLedgerParty;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money the owner borrowed or lent personally. Only the owner can see or change it.
 * Not part of the shop cash or the Day Book. The names in the JSON are the ones the screen uses.
 */
class OwnerLedgerController extends Controller
{
    private const TYPES = ['Borrowed', 'Lent'];

    // Entry type => the party it belongs to, and whether it adds new money
    private const ENTRIES = [
        'Borrow_More' => ['Borrowed', true],
        'Pay_Back' => ['Borrowed', false],
        'Lend_More' => ['Lent', true],
        'Receive_Back' => ['Lent', false],
    ];

    public function index(): JsonResponse
    {
        $parties = OwnerLedgerParty::orderByDesc('id')->get();
        $byId = $parties->keyBy('id');
        $history = OwnerLedgerEntry::whereIn('party_id', $byId->keys())->orderByDesc('id')->get();

        return response()->json(['status' => true, 'data' => [
            'parties' => $parties->map(fn ($p) => [
                'id' => (int) $p->uid,
                'name' => $p->name,
                'phone' => $p->phone ?: 'N/A',
                'type' => $p->type,
                'initialAmount' => (float) $p->initial_amount,
                'totalReturned' => (float) $p->total_returned,
                'date' => $p->date->toDateString(),
                'notes' => $p->notes ?? '',
                // Paid more than the amount = an advance, so the record is still open
                'status' => round((float) $p->total_returned - (float) $p->initial_amount, 2) === 0.0 ? 'Cleared' : 'Active',
            ])->values(),
            'history' => $history->map(fn ($e) => [
                'id' => $e->uid,
                'partyId' => (int) $byId[$e->party_id]->uid,
                'partyName' => $byId[$e->party_id]->name,
                'txnType' => $e->txn_type,
                'amount' => (float) $e->amount,
                'date' => $e->date->toDateString(),
                'paymentMode' => $e->payment_mode ?? '',
                'notes' => $e->notes ?? '',
            ])->values(),
        ]]);
    }

    public function storeParty(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uid' => 'required|integer|min:1',
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'type' => 'required|in:'.implode(',', self::TYPES),
            'amount' => 'required|numeric|gt:0|max:999999999',
            'date' => 'required|date_format:Y-m-d',
            'notes' => 'nullable|string|max:500',
        ]);

        OwnerLedgerParty::withTrashed()->firstOrCreate(['uid' => $data['uid']], [
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'type' => $data['type'],
            'initial_amount' => $data['amount'],
            'date' => $data['date'],
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['status' => true, 'message' => "Personal record added for {$data['name']}"], 201);
    }

    public function storeEntry(Request $request, $uid): JsonResponse
    {
        $data = $request->validate([
            'uid' => 'required|string|max:40',
            'txn_type' => 'required|in:'.implode(',', array_keys(self::ENTRIES)),
            'amount' => 'required|numeric|gt:0|max:999999999',
            'date' => 'required|date_format:Y-m-d',
            'payment_mode' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:500',
        ]);

        DB::transaction(function () use ($data, $uid) {
            // Locked, so two devices saving at once cannot spoil the totals
            $party = OwnerLedgerParty::where('uid', $uid)->lockForUpdate()->firstOrFail();
            if ($party->entries()->where('uid', $data['uid'])->exists()) {
                return;
            }

            [$type, $adds] = self::ENTRIES[$data['txn_type']];
            if ($type !== $party->type) {
                throw ValidationException::withMessages(['txn_type' => 'This entry does not fit this record.']);
            }

            // More than what is left may be paid: the extra stays on this record as an advance
            $party->entries()->create($data);
            $column = $adds ? 'initial_amount' : 'total_returned';
            $party->update([$column => (float) $party->{$column} + (float) $data['amount']]);
        });

        return response()->json(['status' => true, 'message' => 'Entry saved.'], 201);
    }

    public function updatePhone(Request $request, $uid): JsonResponse
    {
        $data = $request->validate(['phone' => 'required|string|max:30']);
        OwnerLedgerParty::where('uid', $uid)->firstOrFail()->update($data);

        return response()->json(['status' => true, 'message' => 'Number saved.']);
    }

    public function destroyParty($uid): JsonResponse
    {
        OwnerLedgerParty::where('uid', $uid)->firstOrFail()->delete();

        return response()->json(['status' => true, 'message' => 'Record deleted successfully']);
    }

    /**
     * Takes over the records that were saved in a browser. Only records the database does not have yet
     * are added (a deleted one does not come back), so it is safe from every phone and computer.
     */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parties' => 'required|array|max:2000',
            'parties.*.id' => 'required|integer|min:1',
            'parties.*.name' => 'required|string',
            'parties.*.type' => 'required|in:'.implode(',', self::TYPES),
            'parties.*.initialAmount' => 'required|numeric',
            'history' => 'present|array|max:20000',
        ]);

        $added = DB::transaction(function () use ($request, $data) {
            $added = 0;
            $history = collect($request->input('history'))->reverse(); // oldest first

            foreach (array_reverse($request->input('parties')) as $row) {
                if (OwnerLedgerParty::withTrashed()->where('uid', $row['id'])->exists()) {
                    continue;
                }
                $phone = $row['phone'] ?? null;
                $party = OwnerLedgerParty::create([
                    'uid' => $row['id'],
                    'name' => mb_substr($row['name'], 0, 255),
                    'phone' => $phone === 'N/A' ? null : mb_substr((string) $phone, 0, 30),
                    'type' => $row['type'],
                    'initial_amount' => $row['initialAmount'],
                    'total_returned' => $row['totalReturned'] ?? 0,
                    'date' => substr($row['date'] ?? now()->toDateString(), 0, 10),
                    'notes' => mb_substr((string) ($row['notes'] ?? ''), 0, 500),
                ]);
                $added++;

                foreach ($history->where('partyId', $row['id']) as $i => $entry) {
                    if (! isset(self::ENTRIES[$entry['txnType'] ?? ''])) {
                        continue;
                    }
                    $uid = (string) ($entry['id'] ?? "OLD-$i");
                    // Two old entries can carry the same number: both are kept
                    if ($party->entries()->where('uid', $uid)->exists()) {
                        $uid .= "-$i";
                    }
                    $party->entries()->create([
                        'uid' => $uid,
                        'txn_type' => $entry['txnType'],
                        'amount' => $entry['amount'],
                        'date' => substr($entry['date'] ?? $party->date->toDateString(), 0, 10),
                        'payment_mode' => $entry['paymentMode'] ?? null,
                        'notes' => mb_substr((string) ($entry['notes'] ?? ''), 0, 500),
                    ]);
                }
            }

            return $added;
        });

        return response()->json(['status' => true, 'message' => "$added records moved to the database.", 'data' => ['added' => $added]]);
    }
}
