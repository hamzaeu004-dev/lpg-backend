<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class BillTotal
{
    /** What the customer has to pay. The discount is in rupees and must be less than the bill. */
    public static function afterDiscount(float $billAmount, float $discount): float
    {
        if ($discount > 0 && $discount >= round($billAmount, 2)) {
            throw ValidationException::withMessages([
                'discount' => 'Discount Rs '.number_format($discount).' must be less than the bill (Rs '.number_format($billAmount).').',
            ]);
        }

        return round($billAmount - $discount, 2);
    }
}
