<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cylinders moved from one branch to another.
 * sent: out of the sender's stock, on the way. received: in the other branch's stock.
 * rejected (by the receiver) / cancelled (by the sender): back in the sender's stock.
 */
class StockTransfer extends Model
{
    public const STATUS_SENT = 'sent';
    public const STATUS_RECEIVED = 'received';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'from_branch_id', 'to_branch_id', 'cylinder_size_id', 'regulator_number', 'condition',
        'quantity', 'status', 'note', 'created_by', 'closed_by', 'closed_at',
    ];

    protected $casts = [
        'regulator_number' => 'integer',
        'quantity' => 'integer',
        'closed_at' => 'datetime',
    ];

    public function fromBranch()
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch()
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function cylinderSize()
    {
        return $this->belongsTo(CylinderSize::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
