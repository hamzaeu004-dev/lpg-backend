<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One member (or one share) of a committee, with an own installment */
class CommitteeMember extends Model
{
    protected $fillable = [
        'committee_id',
        'name',
        'phone',
        'installment_amount', // per month or per day
        'turn',               // place in the list
    ];

    protected $casts = [
        'installment_amount' => 'decimal:2',
        'turn' => 'integer',
    ];

    public function committee()
    {
        return $this->belongsTo(Committee::class);
    }

    public function payments()
    {
        return $this->hasMany(CommitteePayment::class);
    }

    public function payouts()
    {
        return $this->hasMany(CommitteePayout::class)->orderBy('paid_on')->orderBy('id');
    }

    public function hasMoney(): bool
    {
        return $this->payments()->exists() || $this->payouts()->exists();
    }
}
