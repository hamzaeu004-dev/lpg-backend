<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Installment money received from a committee member (can be a part of a month or several months) */
class CommitteePayment extends Model
{
    public const PAYMENT_METHODS = ['cash', 'bank_transfer', 'cheque', 'jazzcash', 'easypaisa'];

    protected $fillable = [
        'committee_member_id',
        'amount',
        'payment_date',
        'payment_method',
        'note',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'date:Y-m-d',
    ];

    public function member()
    {
        return $this->belongsTo(CommitteeMember::class, 'committee_member_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
