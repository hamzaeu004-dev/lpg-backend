<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Staff extends Model
{
    protected $table = 'staff';

    protected $fillable = [
        'branch_id',
        'name',
        'phone',
        'designation',
        'monthly_salary',
        'joined_on',
        'note',
        'status',
        'created_by',
    ];

    protected $casts = [
        'monthly_salary' => 'decimal:2',
        'joined_on' => 'date:Y-m-d',
        'status' => 'boolean',
    ];

    public function payments()
    {
        return $this->hasMany(StaffPayment::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /** Advance given and not yet cut from a salary */
    public function advanceBalance(): float
    {
        return round((float) $this->payments()->where('type', StaffPayment::ADVANCE)->sum('amount')
            - (float) $this->payments()->sum('advance_deducted'), 2);
    }
}
