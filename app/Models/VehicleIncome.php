<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One job of a vehicle and what it earns. The money received for it is in the receipts. */
class VehicleIncome extends Model
{
    protected $fillable = [
        'vehicle_id',
        'income_date',
        'party_name',
        'party_phone',
        'title',          // the work: trip from .. to ..
        'total_amount',
        'note',
        'created_by',
    ];

    protected $casts = [
        'income_date' => 'date:Y-m-d',
        'total_amount' => 'decimal:2',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** What was spent on this trip */
    public function expenses()
    {
        return $this->hasMany(VehicleExpense::class)->orderBy('id');
    }

    public function receipts()
    {
        return $this->hasMany(VehicleReceipt::class)->orderBy('payment_date')->orderBy('id');
    }
}
