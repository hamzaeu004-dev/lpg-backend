<?php

namespace App\Models;

use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

class VehicleExpense extends Model
{
    // With a branch the money is in that branch's Day Book; closed days cannot be changed
    use LockedByDayBook;

    protected $dayBookDateColumn = 'expense_date';

    public const KINDS = ['fuel', 'repair', 'document', 'salary', 'other'];

    protected $fillable = [
        'vehicle_id',
        'vehicle_income_id', // the trip it was spent on (empty = general expense)
        'branch_id',      // drawer the money came from (empty = not in the Day Book)
        'payment_method',
        'kind',
        'amount',
        'expense_date',
        'title',          // repair work, or the document name
        'vendor',         // mechanic / shop
        'litres',         // fuel only
        'meter_reading',  // fuel only (km)
        'expires_on',     // document only
        'salary_month',   // salary only (Y-m)
        'note',
        'created_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'expense_date' => 'date:Y-m-d',
        'litres' => 'decimal:2',
        'meter_reading' => 'integer',
        'expires_on' => 'date:Y-m-d',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
