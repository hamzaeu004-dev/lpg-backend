<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    public const TYPES = ['truck', 'pickup', 'car', 'bike', 'other'];

    protected $fillable = [
        'name',
        'plate_number',
        'type',
        'driver_name',
        'driver_phone',
        'purchase_price',
        'purchase_date',
        'note',
        'status',
        'created_by',
    ];

    protected $casts = [
        'purchase_price' => 'decimal:2',
        'purchase_date' => 'date:Y-m-d',
        'status' => 'boolean',
    ];

    public function incomes()
    {
        return $this->hasMany(VehicleIncome::class)->orderByDesc('income_date')->orderByDesc('id');
    }

    public function expenses()
    {
        return $this->hasMany(VehicleExpense::class)->orderByDesc('expense_date')->orderByDesc('id');
    }
}
