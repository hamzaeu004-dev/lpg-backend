<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MilkEntry;
use App\Models\MilkRate;
use App\Services\MilkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Milk sale rates and the milk report.
 */
class MilkReportController extends Controller
{
    public function rates(): JsonResponse
    {
        try {
            $rates = MilkRate::pluck('sale_rate', 'milk_type');

            return response()->json([
                'status' => true,
                'message' => 'Milk rates retrieved successfully.',
                'data' => ['cow' => (float) ($rates['cow'] ?? 0), 'buffalo' => (float) ($rates['buffalo'] ?? 0)],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch milk rates.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function saveRates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cow' => 'required|numeric|min:0|max:99999',
            'buffalo' => 'required|numeric|min:0|max:99999',
        ]);

        try {
            foreach (MilkEntry::TYPES as $type) {
                MilkRate::updateOrCreate(['milk_type' => $type], ['sale_rate' => $validated[$type]]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Milk rates saved successfully.',
                'data' => $validated,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save milk rates.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Day by day: milk bought, sold and wasted. Profit = sale - purchase (wasted milk is already paid for in the purchase). */
    public function index(Request $request, MilkService $milk): JsonResponse
    {
        $filters = $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ]);

        try {
            $branchId = $filters['branch_id'] ?? null;

            $rows = MilkEntry::query()
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->whereBetween('entry_date', [$filters['from'], $filters['to']])
                ->groupBy('entry_date', 'milk_type', 'kind')
                ->selectRaw('entry_date, milk_type, kind, SUM(quantity_kg) AS kg, SUM(total_amount) AS amount')
                ->toBase()
                ->get();

            $totals = function ($list) {
                $sum = fn ($kind, $column) => round((float) $list->where('kind', $kind)->sum($column), 3);

                return [
                    'purchase_kg' => $sum('purchase', 'kg'),
                    'purchase_amount' => $sum('purchase', 'amount'),
                    'sale_kg' => $sum('sale', 'kg'),
                    'sale_amount' => $sum('sale', 'amount'),
                    'waste_kg' => $sum('waste', 'kg'),
                    'profit' => round($sum('sale', 'amount') - $sum('purchase', 'amount'), 2),
                ];
            };

            return response()->json([
                'status' => true,
                'message' => 'Milk report retrieved successfully.',
                'data' => [
                    'summary' => $totals($rows),
                    'by_type' => collect(MilkEntry::TYPES)
                        ->map(fn ($type) => ['milk_type' => $type] + $totals($rows->where('milk_type', $type))),
                    'days' => $rows->groupBy('entry_date')->sortKeysDesc()
                        ->map(fn ($list, $date) => ['date' => substr($date, 0, 10)] + $totals($list))->values(),
                    'stock' => $milk->stock($branchId ? (int) $branchId : null),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch the milk report.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
