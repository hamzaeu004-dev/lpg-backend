<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Second purchase type: buying NEW cylinders (filled or empty) from any supplier.
 * Existing purchases stay "refill", so old data keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            // refill = empty given, filled taken (billed per kg)
            // new_cylinder = new cylinders bought (billed per cylinder)
            $table->string('purchase_type', 20)->default('refill')->after('id')->index();

            // New cylinder purchases have no per-kg rate
            $table->decimal('rate_per_kg', 10, 2)->nullable()->change();
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            // New cylinder purchase only: did the cylinder come filled or empty
            $table->string('condition', 10)->default('filled')->after('regulator_number');
            // New cylinder purchase only: price of one cylinder body, and of the gas inside it
            // (if the supplier gives one combined price, it goes in cylinder_price and gas_price stays 0)
            $table->decimal('cylinder_price', 12, 2)->nullable()->after('total_kg');
            $table->decimal('gas_price', 12, 2)->nullable()->after('cylinder_price');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->dropColumn(['condition', 'cylinder_price', 'gas_price']);
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropIndex(['purchase_type']);
            $table->dropColumn('purchase_type');
            $table->decimal('rate_per_kg', 10, 2)->nullable(false)->change();
        });
    }
};
