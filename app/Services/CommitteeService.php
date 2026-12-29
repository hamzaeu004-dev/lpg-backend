<?php

namespace App\Services;

use App\Models\Committee;
use App\Models\CommitteeMember;
use Illuminate\Support\Carbon;

/**
 * Committee calculations. Nothing here is saved: everything comes from the payments and the committee money given.
 *
 * Installment = one month (monthly committee) or one day (daily committee). Every member has an own amount.
 * Round = the time after which a committee comes out: 1 month, or round_days days. The number of rounds is set by hand.
 * Share = what a member pays in the whole committee, and so what the member gets from it.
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

    public function rounds(Committee $committee): int
    {
        return $committee->total_rounds ?: max(1, $committee->members->count());
    }

    /** Installments in the whole committee */
    private function installments(Committee $committee): int
    {
        return $this->perRound($committee) * $this->rounds($committee);
    }

    public function installment(Committee $committee, CommitteeMember $member): float
    {
        return (float) ($member->installment_amount ?? $committee->installment_amount);
    }

    public function share(Committee $committee, CommitteeMember $member): float
    {
        return round($this->installment($committee, $member) * $this->installments($committee), 2);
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

    /** Installment of today: 0 = not started yet. It stays on the last one after the end. */
    private function currentInstallment(Committee $committee): int
    {
        return max(0, min($this->installments($committee), $this->installmentOn($committee, self::today())));
    }

    /** What a member paid for every installment: [number => amount], see the rule at the top */
    private function paidPerInstallment(Committee $committee, CommitteeMember $member): array
    {
        $installment = $this->installment($committee, $member);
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
    private function shorts(Committee $committee, CommitteeMember $member, array $paid): array
    {
        $installment = $this->installment($committee, $member);
        $shorts = [];
        for ($n = 1; $n <= $this->currentInstallment($committee); $n++) {
            $amount = round($installment - $paid[$n], 2);
            if ($amount > 0) {
                $shorts[] = ['date' => $this->installmentDate($committee, $n)->toDateString(), 'amount' => $amount];
            }
        }

        return $shorts;
    }

    /** What a member has to pay up to today */
    public function dueNow(Committee $committee, CommitteeMember $member): float
    {
        return round(array_sum(array_column($this->shorts($committee, $member, $this->paidPerInstallment($committee, $member)), 'amount')), 2);
    }

    /**
     * Tick sheet of one date: what each member still has to pay for that day (or month).
     * Returns [member id => ['due' => amount to take if ticked, 'paid' => already paid for it]].
     */
    public function sheet(Committee $committee, Carbon $date): array
    {
        $number = $this->installmentOn($committee, $date);
        if ($number < 1 || $number > $this->installments($committee)) {
            return [];
        }

        return $committee->members->mapWithKeys(function ($m) use ($committee, $number) {
            $paid = $this->paidPerInstallment($committee, $m)[$number];
            $remaining = round($this->share($committee, $m) - (float) $m->payments->sum('amount'), 2);
            $due = max(0, min(round($this->installment($committee, $m) - $paid, 2), $remaining));

            return [$m->id => ['due' => $due, 'paid' => $paid]];
        })->all();
    }

    /** The member's account round by round: to pay, paid and short up to today */
    private function periods(Committee $committee, CommitteeMember $member, array $paid): array
    {
        $perRound = $this->perRound($committee);
        $installment = $this->installment($committee, $member);
        $current = $this->currentInstallment($committee);
        $periods = [];

        for ($round = 1; $round <= $this->rounds($committee); $round++) {
            $first = ($round - 1) * $perRound + 1;
            $amounts = array_slice($paid, $first - 1, $perRound);
            $dueCount = max(0, min($perRound, $current - $first + 1)); // installments of this round up to today

            $periods[] = [
                'round' => $round,
                'from' => $this->installmentDate($committee, $first)->toDateString(),
                'to' => $this->installmentDate($committee, $round * $perRound)->toDateString(),
                'due' => round($installment * $perRound, 2),
                'paid' => round(array_sum($amounts), 2),
                'short' => round($installment * $dueCount - array_sum(array_slice($amounts, 0, $dueCount)), 2),
            ];
        }

        return $periods;
    }

    /** Rounds that are complete up to today. Monthly: from the first day of the month. Daily: on the last day of the round. */
    public function openRounds(Committee $committee): int
    {
        return intdiv($this->currentInstallment($committee), $this->perRound($committee));
    }

    /** The day of the next committee. Null = no more rounds. */
    public function nextPotDate(Committee $committee): ?Carbon
    {
        $next = $this->openRounds($committee) + 1;

        return $next > $this->rounds($committee) ? null : $this->installmentDate($committee, $next * $this->perRound($committee));
    }

    /** Totals and one row per member. Needs members.payments and members.payouts loaded. */
    public function details(Committee $committee): array
    {
        $current = $this->currentInstallment($committee);
        $today = self::today()->toDateString();

        $members = $committee->members->map(function ($m) use ($committee, $current, $today) {
            $installment = $this->installment($committee, $m);
            $share = $this->share($committee, $m);
            $paid = round((float) $m->payments->sum('amount'), 2);
            $given = round((float) $m->payouts->sum('amount'), 2);
            $paidPerInstallment = $this->paidPerInstallment($committee, $m);
            $shorts = $this->shorts($committee, $m, $paidPerInstallment);

            return [
                'id' => $m->id,
                'name' => $m->name,
                'phone' => $m->phone,
                'installment' => $installment,
                'share' => $share,                                                  // pays in total = gets in total
                'paid' => $paid,
                'remaining' => round($share - $paid, 2),                            // until the committee ends
                'due_now' => round(array_sum(array_column($shorts, 'amount')), 2),  // up to this month or today
                'shorts' => $shorts,
                'installments_paid' => count(array_filter($paidPerInstallment, fn ($amount) => $amount >= $installment)),
                'paid_now' => $paidPerInstallment[$current] ?? 0,                   // for this month or today
                'received_today' => round((float) $m->payments->filter(fn ($p) => $p->payment_date->toDateString() === $today)->sum('amount'), 2),
                'given' => $given,                                                  // committee money given to this member
                'to_give' => round($share - $given, 2),
                'payouts' => $m->payouts->values(),
                'periods' => $this->periods($committee, $m, $paidPerInstallment),
            ];
        })->values();

        $perInstallment = round($members->sum('installment'), 2);

        return [
            'id' => $committee->id,
            'name' => $committee->name,
            'note' => $committee->note,
            'installment_amount' => (float) $committee->installment_amount,         // usual amount, for new members
            'round_days' => $committee->round_days,                                 // null = monthly
            'start_date' => $committee->start_date->toDateString(),
            'rounds' => $this->rounds($committee),
            'installments' => $this->installments($committee),
            'current_installment' => $current,
            'open_rounds' => $this->openRounds($committee),
            'next_pot_date' => $this->nextPotDate($committee)?->toDateString(),
            'per_installment' => $perInstallment,                                   // all members, one day or month
            'round_collection' => round($perInstallment * $this->perRound($committee), 2),
            'collected_now' => round($members->sum('paid_now'), 2),
            'received_today' => round($members->sum('received_today'), 2),
            'due_now' => round($members->sum('due_now'), 2),
            'total_collected' => round($members->sum('paid'), 2),
            'total_paid_out' => round($members->sum('given'), 2),
            'started' => $members->contains(fn ($m) => $m['paid'] > 0 || $m['given'] > 0),
            'completed' => $members->isNotEmpty() && $members->every(fn ($m) => $m['remaining'] <= 0 && $m['to_give'] <= 0),
            'members' => $members,
        ];
    }
}
