<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Milk\MilkPartyRequest;
use App\Http\Requests\Milk\MilkPaymentRequest;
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
 * Milk customers and milk suppliers with their ledger and payments.
 * Both use this controller; the route sets "type" (customer / supplier).
 */
class MilkPartyController extends Controller
{
    public function __construct(private MilkService $milk)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['branch_id' => 'nullable|exists:branches,id']);

        try {
            $parties = MilkParty::with('branch:id,name')
                ->where('type', $request->route('type'))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
                ->withSum('entries as bills', 'total_amount')
                ->withSum('payments as paid', 'amount')
                ->orderBy('name')
                ->get()
                ->each(fn ($p) => $p->setAttribute('balance',
                    round((float) $p->opening_balance + (float) $p->bills - (float) $p->paid, 2)));

            return response()->json([
                'status' => true,
                'message' => 'Milk accounts retrieved successfully.',
                'data' => [
                    'parties' => $parties,
                    'total_balance' => round($parties->sum('balance'), 2),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch milk accounts.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(MilkPartyRequest $request): JsonResponse
    {
        try {
            $party = MilkParty::create($request->validated() + ['type' => $request->route('type')]);

            return response()->json([
                'status' => true,
                'message' => 'Milk '.$party->type.' added successfully.',
                'data' => $party->load('branch:id,name'),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to add the milk account.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(MilkPartyRequest $request): JsonResponse
    {
        try {
            $party = MilkParty::where('type', $request->route('type'))->findOrFail($request->route('id'));

            DB::transaction(function () use ($party, $request) {
                $this->milk->lockBranch($party->branch_id);
                $party->update($request->validated());

                // A smaller opening balance cannot leave the account in advance
                $this->milk->ensureNoAdvance($party, 'opening_balance');
            });

            return response()->json([
                'status' => true,
                'message' => 'Milk '.$party->type.' updated successfully.',
                'data' => $party->load('branch:id,name'),
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Milk account not found.',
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
                'message' => 'Unable to update the milk account.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy(Request $request): JsonResponse
    {
        try {
            $party = MilkParty::where('type', $request->route('type'))->findOrFail($request->route('id'));

            if ($party->entries()->exists() || $party->payments()->exists() || (float) $party->opening_balance > 0) {
                return response()->json([
                    'status' => false,
                    'message' => 'This account has a ledger and cannot be deleted. Make it inactive instead.',
                ], 422);
            }

            $party->delete();

            return response()->json([
                'status' => true,
                'message' => 'Milk '.$party->type.' deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Milk account not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the milk account.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Ledger for a period (from, to). Also used for the monthly bill. */
    public function ledger(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $party = MilkParty::with('branch')
                ->where('type', $request->route('type'))->findOrFail($request->route('id'));

            $from = $filters['from'] ?? null;
            $to = $filters['to'] ?? null;

            $entries = MilkEntry::where('milk_party_id', $party->id)
                ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
                ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
                ->orderBy('id')->get();
            $payments = MilkPayment::with('entry:id,kind')->where('milk_party_id', $party->id)
                ->when($from, fn ($q) => $q->where('payment_date', '>=', $from))
                ->when($to, fn ($q) => $q->where('payment_date', '<=', $to))
                ->orderBy('id')->get();

            $opening = $from ? $this->milk->balance($party, $from) : round((float) $party->opening_balance, 2);
            $balance = $opening;

            // Bills and payments together by date; on the same day the bill comes first
            $rows = $entries->toBase()->map(fn ($e) => [
                'key' => 'e'.$e->id,
                'date' => $e->entry_date->toDateString(),
                'order' => 0,
                'ref' => $e->ref,
                'milk_type' => $e->milk_type,
                'shift' => $e->shift,
                'quantity_kg' => (float) $e->quantity_kg,
                'rate' => (float) $e->rate,
                'bill' => (float) $e->total_amount,
                'paid' => 0,
                'payment_id' => null,
                'payment_method' => null,
            ])->concat($payments->toBase()->map(fn ($p) => [
                'key' => 'p'.$p->id,
                'date' => $p->payment_date->toDateString(),
                'order' => 1,
                'ref' => $p->entry?->ref,
                'milk_type' => null,
                'shift' => null,
                'quantity_kg' => null,
                'rate' => null,
                'bill' => 0,
                'paid' => (float) $p->amount,
                // Only a payment made on its own can be deleted from the ledger
                'payment_id' => $p->milk_entry_id ? null : $p->id,
                'payment_method' => $p->payment_method,
            ]))
                ->sortBy([['date', 'asc'], ['order', 'asc']])
                ->values()
                ->map(function ($row) use (&$balance) {
                    $balance = round($balance + $row['bill'] - $row['paid'], 2);

                    return $row + ['balance' => $balance];
                });

            return response()->json([
                'status' => true,
                'message' => 'Milk ledger retrieved successfully.',
                'data' => [
                    'party' => $party,
                    'rows' => $rows,
                    'summary' => [
                        'opening_balance' => $opening,
                        'cow_kg' => round($entries->where('milk_type', 'cow')->sum('quantity_kg'), 3),
                        'buffalo_kg' => round($entries->where('milk_type', 'buffalo')->sum('quantity_kg'), 3),
                        'total_bill' => round($entries->sum('total_amount'), 2),
                        'total_paid' => round($payments->sum('amount'), 2),
                        'closing_balance' => $balance,
                        'current_balance' => $this->milk->balance($party),
                    ],
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Milk account not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch the milk ledger.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Money received from a customer / paid to a supplier against the ledger */
    public function pay(MilkPaymentRequest $request): JsonResponse
    {
        try {
            $party = MilkParty::where('type', $request->route('type'))->findOrFail($request->route('id'));

            $payment = DB::transaction(function () use ($party, $request) {
                $this->milk->lockBranch($party->branch_id);

                $payment = MilkPayment::create($request->validated() + [
                    'branch_id' => $party->branch_id,
                    'milk_party_id' => $party->id,
                    'direction' => $party->type === 'customer' ? 'in' : 'out',
                ]);
                $this->milk->ensureNoAdvance($party->refresh());

                return $payment;
            });

            return response()->json([
                'status' => true,
                'message' => 'Payment saved successfully.',
                'data' => $payment,
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Milk account not found.',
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
                'message' => 'Unable to save the payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function deletePayment(Request $request): JsonResponse
    {
        try {
            MilkPayment::whereNull('milk_entry_id')
                ->where('direction', $request->route('type') === 'customer' ? 'in' : 'out')
                ->findOrFail($request->route('id'))
                ->delete();

            return response()->json([
                'status' => true,
                'message' => 'Payment deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Payment not found.',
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
                'message' => 'Unable to delete the payment.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
