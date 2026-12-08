<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional service charges on a cylinder sale or gas sale bill (e.g. a repair), with a short note.
 * total_amount still is the full bill (it includes the service charges).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'gas_sales'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->decimal('service_charges', 12, 2)->default(0)->after('products_amount');
                $table->string('service_note')->nullable()->after('service_charges');
            });
        }
    }

    public function down(): void
    {
        foreach (['sales', 'gas_sales'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn(['service_charges', 'service_note']);
            });
        }
    }
};
