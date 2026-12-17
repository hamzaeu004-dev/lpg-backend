<?php

namespace App\Services;

use App\Models\Committee;
use App\Models\CommitteeMember;
use Illuminate\Support\Carbon;

/**
 * Committee calculations. Nothing here is saved: everything comes from the payments and the pots given.
 *
 * Installment = one month (monthly committee) or one day (daily committee).
 * Round = the installments of one pot: 1 month, or round_days days. There are as many rounds as members.
 *
 * A payment first fills the installment of its own day (or month), then the oldest short ones, then the
 * coming ones as an advance. So a member who missed the 14th and pays one day on the 15th is short for the 14th.
 */
class CommitteeService
{
    /** Today in Pakistan (the server runs on UTC, so its day starts 5 hours late) */
    public static function today(): Carbon
    {
        return Carbon::now('Asia/Karachi');
    }

    /** Installments in one round */
    private function perRound(Committee $committee): int
    {
        return $committee->round_days ?: 1;
    }

    /** What every member pays in the whole committee. It is also the size of the pot. */
    public function pot(Committee $committee): float
    {
        return round((float) $committee->installment_amount * $this->perRound($committee) * $committee->members->count(), 2);
    }

    /** Installment number of a date: 1 = first month or day. Can be below 1 or after the last one. */
    private function installmentOn(Committee $committee, Carbon $date): int
    {
        $start = $committee->start_date;

        return $committee->round_days
            ? (int) Carbon::parse($start->toDateString())->diffInDays(Carbon::parse($date->toDateString())) + 1
            : ($date->year - $start->year) * 12 + $date->month - $start->month + 1;
    }

    /** The day of an installment, or the first day of its month */
    private function installmentDate(Committee $committee, int $number): Carbon
    {
        return $committee->round_days
            ? $committee->start_date->copy()->addDays($number - 1)
            : $committee->start_date->copy()->addMonthsNoOverflow($number - 1);
    }

    /** Installments in the whole committee */
    private function installments(Committee $committee): int
    {
        return $this->perRound($committee) * $committee->members->count();
    }

    /** Installment of today: 0 = not started yet. It stays on the last one after the end. */
    private function currentInstallment(Committee $committee): int
    {
        return max(0, min($this->installments($committee), $this->installmentOn($committee, self::today())));
    }

    /** What a member paid for every installment: [number => amount], see the rule at the top */
    private function paidPerInstallment(Committee $committee, CommitteeMember $member): array
    {
        $installment = (float) $committee->installment_amount;
        $paid = array_fill(1, $this->installments($committee), 0.0);
        $oldest = 1; // every installment before this one is full

        foreach ($member->payments->sortBy([['payment_date', 'asc'], ['id', 'asc']]) as $payment) {
            $left = (float) $payment->amount;
            $number = $this->installmentOn($committee, $payment->payment_date);

            while ($left > 0 && $oldest <= count($paid)) {
                $number = isset($paid[$number]) ? $number : $oldest;
                $part = min($left, round($installment - $paid[$number], 2));
                $paid[$number] = round($paid[$number] + $part, 2);
                $left = round($left - $part, 2);

                $number = null; // only the first part goes to the payment's own day
                while ($oldest <= count($paid) && $paid[$oldest] >= $installment) {
                    $oldest++;
                }
            }
        }

        return $paid;
    }

    /** Short installments up to today, oldest first: [['date' => ..., 'amount' => still unpaid]] */
    private function shorts(Committee $committee, array $paid): array
    {
        $shorts = [];
        for ($n = 1; $n <= $this->currentInstallment($committee); $n++) {
            $amount = round((float) $committee->installment_amount - $paid[$n], 2);
            if ($amount > 0) {
                $shorts[] = ['date' => $this->installmentDate($committee, $n)->toDateString(), 'amount' => $amount];
            }
        }

        return $shorts;
    }

    /** What a member has to pay up to today */
    public function dueNow(Committee $committee, CommitteeMember $member): float
    {
        return round(array_sum(array_column($this->shorts($committee, $this->paidPerInstallment($committee, $member)), 'amount')), 2);
    }

    /** Pots that may be given up to today. Monthly: from the first day of the month. Daily: on the last day of the round. */
    private function openRounds(Committee $committee): int
    {
        return intdiv($this->currentInstallment($committee), $this->perRound($committee));
    }

    /** The oldest round whose pot is not given yet. Null = nothing to give now. */
    public function potRound(Committee $committee): ?int
    {
        $open = $this->openRounds($committee);

        return $committee->members->filter(fn ($m) => ! $m->paid_out_on && $m->turn <= $open)->min('turn');
    }

    /** From this day the next pot can be given. Null = no more rounds. */
    public function nextPotDate(Committee $committee): ?Carbon
    {
        $next = $this->openRounds($committee) + 1;
        if ($next > $committee->members->count()) {
            return null;
        }

        // Monthly: the first day of the month. Daily: the last day of the round.
        return $this->installmentDate($committee, $next * $this->perRound($committee));
    }

    /** Totals and one row per member. Needs members.payments loaded. */
    public function details(Committee $committee): array
    {
        $installment = (float) $committee->installment_amount;
        $rounds = $committee->members->count();
        $current = $this->currentInstallment($committee);
        $pot = $this->pot($committee);

        $today = self::today()->toDateString();

        $members = $committee->members->map(function ($m) use ($committee, $installment, $current, $pot, $today) {
            $paid = round((float) $m->payments->sum('amount'), 2);
            $paidPerInstallment = $this->paidPerInstallment($committee, $m);
            $shorts = $this->shorts($committee, $paidPerInstallment);

            return [
                'id' => $m->id,
                'name' => $m->name,
                'phone' => $m->phone,
                'turn' => $m->turn,
                'paid' => $paid,
                'remaining' => round($pot - $paid, 2),                              // until the committee ends
                'due_now' => round(array_sum(array_column($shorts, 'amount')), 2),  // up to this month or today
                'shorts' => $shorts,
                'installments_paid' => count(array_filter($paidPerInstallment, fn ($amount) => $amount >= $installment)),
                'paid_now' => $paidPerInstallment[$current] ?? 0,                   // for this month or today
                'received_today' => round((float) $m->payments->filter(fn ($p) => $p->payment_date->toDateString() === $today)->sum('amount'), 2),
                'paid_out_on' => $m->paid_out_on?->toDateString(),
                'paid_out_amount' => $m->paid_out_amount === null ? null : (float) $m->paid_out_amount,
                'paid_out_method' => $m->paid_out_method,
                'paid_out_note' => $m->paid_out_note,
            ];
        })->values();

        return [
            'id' => $committee->id,
            'name' => $committee->name,
            'note' => $committee->note,
            'installment_amount' => $installment,
            'round_days' => $committee->round_days,                                 // null = monthly
            'start_date' => $committee->start_date->toDateString(),
            'rounds' => $rounds,
            'installments' => $this->installments($committee),
            'current_installment' => $current,
            'open_rounds' => $this->openRounds($committee),
            'pot' => $pot,
            'pot_round' => $this->potRound($committee),
            'next_pot_date' => $this->nextPotDate($committee)?->toDateString(),
            'collected_now' => round($members->sum('paid_now'), 2),
            'received_today' => round($members->sum('received_today'), 2),
            'due_now' => round($members->sum('due_now'), 2),
            'total_collected' => round($members->sum('paid'), 2),
            'total_paid_out' => round($members->sum('paid_out_amount'), 2),
            'started' => $members->contains(fn ($m) => $m['paid'] > 0 || $m['paid_out_on']),
            'completed' => $members->every(fn ($m) => $m['remaining'] <= 0 && $m['paid_out_on']),
            'members' => $members,
        ];
    }
}
