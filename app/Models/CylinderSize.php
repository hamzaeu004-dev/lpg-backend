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
        'status',
    ];

    protected $casts = [
        'status' => 'boolean',
    ];
}
