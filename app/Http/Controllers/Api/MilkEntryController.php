<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Milk\MilkEntryRequest;
use App\Models\MilkEntry;
use App\Models\MilkParty;
use App\Models\MilkPayment;
use App\Services\MilkService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Milk purchase, sale and waste. All three use this controller; the route sets "kind".
 * - Purchase: from a supplier; the unpaid part goes to their ledger.
 * - Sale: walk-in pays in full; a customer may pay part or nothing (monthly account).
 * - Waste: spoiled or left-over milk taken out of stock, no money.
 */
class MilkEntryController extends Controller
{
    public function __construct(private MilkService $milk)
    {
    }

    /** Optional filters: branch_id, milk_type, from, to */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'milk_type' => 'nullable|in:cow,buffalo',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $entries = MilkEntry::with(['branch:id,name', 'party:id,name,phone', 'payment'])
                ->where('kind', $request->route('kind'))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->when($filters['milk_type'] ?? null, fn ($q, $type) => $q->where('milk_type', $type))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->where('entry_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->where('entry_date', '<=', $date))
                ->orderByDesc('entry_date')
                ->orderByDesc('id')
                ->get();

            $paid = $entries->sum(fn ($e) => (float) $e->payment?->amount);

            return response()->json([
                'status' => true,
                'message' => 'Milk entries retrieved successfully.',
                'data' => [
                    'entries' => $entries,
                    'summary' => [
                        'total_kg' => round($entries->sum('quantity_kg'), 3),
                        'total_amount' => round($entries->sum('total_amount'), 2),
                        'total_paid' => round($paid, 2),
                        'total_due' => round($entries->sum('total_amount') - $paid, 2),
                    ],
                    'stock' => $this->milk->stock(isset($filters['branch_id']) ? (int) $filters['branch_id'] : null),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch milk entries.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(MilkEntryRequest $request): JsonResponse
    {
        try {
            $kind = $request->route('kind');
            $validated = $request->validated();

            $entry = DB::transaction(function () use ($kind, $validated) {
                $this->milk->lockBranch((int) $validated['branch_id']);

                $entry = new MilkEntry(['kind' => $kind]);
                $this->saveEntry($entry, $validated);

                return $entry;
            });

            return response()->json([
                'status' => true,
                'message' => 'Milk '.$kind.' saved successfully.',
                'data' => $entry->load(['branch:id,name', 'party:id,name,phone', 'payment']),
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
                'message' => 'Unable to save the milk entry.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(MilkEntryRequest $request): JsonResponse
    {
        try {
            $kind = $request->route('kind');
            $entry = MilkEntry::where('kind', $kind)->findOrFail($request->route('id'));

            DB::transaction(function () use ($entry, $request) {
                $this->milk->lockBranch($entry->branch_id);
                $this->saveEntry($entry->refresh(), $request->validated());
            });

            return response()->json([
                'status' => true,
                'message' => 'Milk '.$kind.' updated successfully.',
                'data' => $entry->load(['branch:id,name', 'party:id,name,phone', 'payment']),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Milk entry not found.',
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
                'message' => 'Unable to update the milk entry.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy(Request $request): JsonResponse
    {
        try {
            $kind = $request->route('kind');
            $entry = MilkEntry::where('kind', $kind)->findOrFail($request->route('id'));

            DB::transaction(function () use ($entry) {
                $this->milk->lockBranch($entry->branch_id);

                $party = $entry->party;
                $entry->payment?->delete();
                $entry->delete();

                $this->milk->ensureStock($entry->branch_id);
                if ($party) {
                    $this->milk->ensureNoAdvance($party);
                }
            });

            return response()->json([
                'status' => true,
                'message' => 'Milk '.$kind.' deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Milk entry not found.',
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
                'message' => 'Unable to delete the milk entry.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Save the entry and the money paid with it, then check stock and ledger (a failed check rolls all back) */
    private function saveEntry(MilkEntry $entry, array $data): void
    {
        $entry->fill($data);
        $entry->total_amount = round((float) $entry->quantity_kg * (float) $entry->rate, 2);
        $entry->save();

        if ($entry->kind !== 'waste') {
            $total = (float) $entry->total_amount;
            $paid = $entry->milk_party_id ? round((float) ($data['paid_amount'] ?? 0), 2) : $total;

            if ($paid > $total) {
                throw ValidationException::withMessages([
                    'paid_amount' => 'Paid amount cannot be more than the bill (Rs '.number_format($total, 2).').',
                ]);
            }

            $payment = MilkPayment::where('milk_entry_id', $entry->id)->first();

            if ($paid > 0) {
                ($payment ?? new MilkPayment())->fill([
                    'branch_id' => $entry->branch_id,
                    'milk_party_id' => $entry->milk_party_id,
                    'milk_entry_id' => $entry->id,
                    'direction' => $entry->kind === 'sale' ? 'in' : 'out',
                    'amount' => $paid,
                    'payment_date' => $entry->entry_date,
                    'payment_method' => $data['payment_method'] ?? 'cash',
                ])->save();
            } else {
                $payment?->delete();
            }
        }

        $this->milk->ensureStock($entry->branch_id);

        if ($entry->milk_party_id) {
            $this->milk->ensureNoAdvance(MilkParty::findOrFail($entry->milk_party_id), 'quantity_kg');
        }
    }
}
