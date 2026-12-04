<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In one sale the customer can take one cylinder for home and another for a shop,
 * so "home" or "shop" is saved on each sale item (row), not on the sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('sale_for', 10)->default('home')->after('regulator_number')->index();
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex(['sale_for']);
            $table->dropColumn('sale_for');
        });
    }
};
