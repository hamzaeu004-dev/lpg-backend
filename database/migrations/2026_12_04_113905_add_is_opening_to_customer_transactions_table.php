<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opening balance = old dues of a customer from before the software (manual records).
 * Saved as one debit row with is_opening = true, so it can be found and changed later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_transactions', function (Blueprint $table) {
            $table->boolean('is_opening')->default(false)->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('customer_transactions', function (Blueprint $table) {
            $table->dropColumn('is_opening');
        });
    }
};
