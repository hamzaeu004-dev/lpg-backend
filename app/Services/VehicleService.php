<?php

namespace App\Services;

use App\Models\Vehicle;
use App\Models\VehicleExpense;
use Illuminate\Support\Carbon;

/**
 * Vehicle totals. Nothing here is saved: everything comes from the expenses of the vehicle.
 */
class VehicleService
{
    /** A document that ends within this many days is shown as "soon" */
    public const SOON_DAYS = 30;

    /** Today in Pakistan (the server runs on UTC) */
    public static function today(): Carbon
    {
        return Carbon::now('Asia/Karachi')->startOfDay();
    }

    /** Totals of one vehicle. Needs expenses and incomes.receipts loaded. */
    public function details(Vehicle $vehicle): array
    {
        $expenses = $vehicle->expenses;
        $today = self::today();
        $month = $today->format('Y-m');

        $byKind = [];
        foreach (VehicleExpense::KINDS as $kind) {
            $byKind[$kind] = round((float) $expenses->where('kind', $kind)->sum('amount'), 2);
        }
        $spent = round(array_sum($byKind), 2);
        $documents = $this->documents($expenses, $today);
        $earned = round((float) $vehicle->incomes->sum('total_amount'), 2);
        $received = round((float) $vehicle->incomes->sum(fn ($i) => (float) $i->receipts->sum('amount')), 2);

        return [
            'id' => $vehicle->id,
            'name' => $vehicle->name,
            'plate_number' => $vehicle->plate_number,
            'type' => $vehicle->type,
            'driver_name' => $vehicle->driver_name,
            'driver_phone' => $vehicle->driver_phone,
            'purchase_price' => (float) $vehicle->purchase_price,
            'purchase_date' => $vehicle->purchase_date?->toDateString(),
            'note' => $vehicle->note,
            'status' => $vehicle->status,
            'expense_count' => $expenses->count(),
            'income_count' => $vehicle->incomes->count(),
            'earned' => $earned,                                                    // all jobs, also udhaar
            'received' => $received,                                                // cash in
            'udhaar' => round($earned - $received, 2),                              // still to be received
            'profit' => round($earned - $spent, 2),                                  // earned - expenses (price not counted)
            'cash_balance' => round($received - $spent, 2),                          // cash in - cash out
            'total_spent' => $spent,                                                // all expenses, without the price
            'total_cost' => round((float) $vehicle->purchase_price + $spent, 2),     // price + all expenses
            'this_month' => round((float) $expenses->filter(fn ($e) => $e->expense_date->format('Y-m') === $month)->sum('amount'), 2),
            'by_kind' => $byKind,
            'fuel' => $this->fuel($expenses),
            'documents' => $documents,
            'alerts' => count(array_filter($documents, fn ($d) => $d['state'] !== 'ok')),
        ];
    }

    /** Litres, average km per litre and fuel cost per km (needs two fills with the meter reading) */
    private function fuel($expenses): array
    {
        $fills = $expenses->where('kind', 'fuel');
        $withMeter = $fills->filter(fn ($e) => $e->meter_reading !== null)
            ->sortBy([['meter_reading', 'asc'], ['id', 'asc']])
            ->values();

        $average = null;
        $costPerKm = null;
        if ($withMeter->count() >= 2) {
            $km = $withMeter->last()->meter_reading - $withMeter->first()->meter_reading;
            // The first fill only sets the starting point, the others are what the km were driven with
            $rest = $withMeter->slice(1);
            $litres = (float) $rest->sum('litres');
            if ($km > 0 && $litres > 0) {
                $average = round($km / $litres, 2);
                $costPerKm = round((float) $rest->sum('amount') / $km, 2);
            }
        }

        return [
            'litres' => round((float) $fills->sum('litres'), 2),
            'last_meter' => $withMeter->last()?->meter_reading,
            'average' => $average,          // km per litre
            'cost_per_km' => $costPerKm,    // Rs per km
        ];
    }

    /** The newest entry of every document name that has an end date, the closest end first */
    private function documents($expenses, Carbon $today): array
    {
        return $expenses->where('kind', 'document')
            ->filter(fn ($e) => $e->expires_on !== null)
            ->groupBy(fn ($e) => mb_strtolower(trim($e->title)))
            ->map(fn ($group) => $group->sortByDesc('expires_on')->first())
            ->map(function ($e) use ($today) {
                $days = (int) $today->diffInDays($e->expires_on->copy()->startOfDay(), false);

                return [
                    'title' => $e->title,
                    'expires_on' => $e->expires_on->toDateString(),
                    'days_left' => $days,
                    'state' => $days < 0 ? 'expired' : ($days <= self::SOON_DAYS ? 'soon' : 'ok'),
                ];
            })
            ->sortBy('days_left')
            ->values()
            ->all();
    }
}
