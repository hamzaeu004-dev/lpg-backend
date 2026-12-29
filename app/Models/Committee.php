<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Committee extends Model
{
    protected $fillable = [
        'name',
        'installment_amount',
        'round_days',   // daily committee: days from one committee to the next; empty = monthly
        'total_rounds', // how many times the committee comes out
        'start_date',   // monthly: always the first day of a month
        'note',
        'created_by',
    ];

    protected $casts = [
        'installment_amount' => 'decimal:2',
        'round_days' => 'integer',
        'total_rounds' => 'integer',
        'start_date' => 'date:Y-m-d',
    ];

    public function members()
    {
        return $this->hasMany(CommitteeMember::class)->orderBy('turn');
    }

    public function payments()
    {
        return $this->hasManyThrough(CommitteePayment::class, CommitteeMember::class);
    }

    /** After the first money, the days, start and number of rounds are fixed */
    public function hasStarted(): bool
    {
        return $this->payments()->exists() || $this->members()->has('payouts')->exists();
    }
}
