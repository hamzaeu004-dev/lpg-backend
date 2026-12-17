<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One share of a committee. The paid_out_* columns are filled when this share takes the pot. */
class CommitteeMember extends Model
{
    protected $fillable = [
        'committee_id',
        'name',
        'phone',
        'turn',
        'paid_out_on',
        'paid_out_amount',
        'paid_out_method',
        'paid_out_note',
    ];

    protected $casts = [
        'turn' => 'integer',
        'paid_out_on' => 'date:Y-m-d',
        'paid_out_amount' => 'decimal:2',
    ];

    public function committee()
    {
        return $this->belongsTo(Committee::class);
    }

    public function payments()
    {
        return $this->hasMany(CommitteePayment::class);
    }
}
