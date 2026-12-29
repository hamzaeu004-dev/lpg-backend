<?php

namespace App\Models;

use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

/** Money received for a vehicle's job. It goes into the drawer of its branch (Day Book). */
class VehicleReceipt extends Model
{
    use LockedByDayBook;

    // Closed (sent / approved) day book days cannot be changed
    protected $dayBookDateColumn = 'payment_date';

    protected $fillable = [
        'vehicle_income_id',
        'branch_id',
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

    public function income()
    {
        return $this->belongsTo(VehicleIncome::class, 'vehicle_income_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
