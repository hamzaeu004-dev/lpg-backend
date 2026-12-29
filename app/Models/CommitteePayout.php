<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Committee money given to a member: the whole share or a part of it */
class CommitteePayout extends Model
{
    protected $fillable = [
        'committee_member_id',
        'round',
        'amount',
        'paid_on',
        'payment_method',
        'note',
        'created_by',
    ];

    protected $casts = [
        'round' => 'integer',
        'amount' => 'decimal:2',
        'paid_on' => 'date:Y-m-d',
    ];

    public function member()
    {
        return $this->belongsTo(CommitteeMember::class, 'committee_member_id');
    }
}
