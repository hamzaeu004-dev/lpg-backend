<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Committee extends Model
{
    protected $fillable = [
        'name',
        'installment_amount',
        'round_days',   // daily committee: days from one parchi to the next; empty = monthly
        'start_date',   // monthly: always the first day of a month
        'note',
        'created_by',
    ];

    protected $casts = [
        'installment_amount' => 'decimal:2',
        'round_days' => 'integer',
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

    /** After the first installment or pot, the amount, days, start and number of members are fixed */
    public function hasStarted(): bool
    {
        return $this->payments()->exists() || $this->members()->whereNotNull('paid_out_on')->exists();
    }
}
