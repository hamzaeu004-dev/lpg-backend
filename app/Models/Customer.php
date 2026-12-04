<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    // domestic = buys for home, commercial = buys for a shop / hotel
    public const TYPES = ['domestic', 'commercial'];

    // own = customer's own cylinders, ours = we issued our cylinders to the customer
    public const OWNERSHIP = ['own', 'ours'];

    protected $fillable = [
        'name',
        'type',
        'phone',
        'email',
        'address',
        'notes',      // important info about the customer, shown in the sale form
        'cylinder_ownership',
        'issued_cylinders',   // our cylinders the customer keeps permanently
        'security_deposit',   // deposit taken for those cylinders
        'status',
    ];

    protected $casts = [
        'status' => 'boolean',
        'issued_cylinders' => 'integer',
        'security_deposit' => 'decimal:2',
    ];

    public function transactions()
    {
        return $this->hasMany(CustomerTransaction::class);
    }
}
