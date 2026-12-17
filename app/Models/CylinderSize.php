<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CylinderSize extends Model
{
    protected $fillable = [
        'name',
        'weight',
        'empty_value',    // value of one empty cylinder (Rs)
        'filled_value',   // value of one filled cylinder (Rs)
        'for_parchun',    // only these sizes can be opened for parchun (commercial)
        'parchun_loss_kg', // gas that does not come out of an opened cylinder
        'status',
    ];

    protected $casts = [
        'status' => 'boolean',
        'for_parchun' => 'boolean',
    ];
}
