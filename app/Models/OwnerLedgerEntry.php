<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OwnerLedgerEntry extends Model
{
    protected $fillable = ['party_id', 'uid', 'txn_type', 'amount', 'date', 'payment_mode', 'notes'];

    protected $casts = ['date' => 'date:Y-m-d'];
}
