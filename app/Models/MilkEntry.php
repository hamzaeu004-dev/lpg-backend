<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\LockedByDayBook;
use Illuminate\Database\Eloquent\Model;

/**
 * Milk in or out: purchase (from a supplier), sale, or waste.
 */
class MilkEntry extends Model
{
    use BelongsToBranch, LockedByDayBook;

    public const TYPES = ['cow', 'buffalo'];
    public const SHIFTS = ['morning', 'evening'];

    private const REF_PREFIX = ['purchase' => 'MP-', 'sale' => 'MS-', 'waste' => 'MW-'];

    protected $dayBookDateColumn = 'entry_date';

    protected $fillable = [
        'branch_id', 'milk_party_id', 'kind', 'milk_type', 'shift', 'entry_date',
        'quantity_kg', 'rate', 'total_amount', 'note',
    ];

    protected $casts = [
        'entry_date' => 'date:Y-m-d',
    ];

    protected $appends = ['ref'];

    // A sale shows in the Day Book even when unpaid (credit). A purchase only shows through its payment.
    public function countsInDayBook(bool $original = false): bool
    {
        return $this->kind === 'sale';
    }

    /** Bill number, e.g. MS-12 */
    public function getRefAttribute(): string
    {
        return (self::REF_PREFIX[$this->kind] ?? '').$this->id;
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function party()
    {
        return $this->belongsTo(MilkParty::class, 'milk_party_id');
    }

    /** Money paid together with this entry */
    public function payment()
    {
        return $this->hasOne(MilkPayment::class);
    }
}
