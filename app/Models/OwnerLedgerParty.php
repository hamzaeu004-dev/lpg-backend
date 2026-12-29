<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OwnerLedgerParty extends Model
{
    use SoftDeletes;

    protected $fillable = ['uid', 'name', 'phone', 'type', 'initial_amount', 'total_returned', 'date', 'notes'];

    protected $casts = ['date' => 'date:Y-m-d'];

    public function entries()
    {
        return $this->hasMany(OwnerLedgerEntry::class, 'party_id');
    }
}
