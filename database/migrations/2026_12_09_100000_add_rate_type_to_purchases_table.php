<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A gas purchase is priced per kg (one rate for all) or per cylinder (a rate for each row).
 * Old purchases stay per kg.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->string('rate_type', 20)->default('per_kg')->after('rate_per_kg'); // per_kg | per_cylinder
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('rate_per_cylinder', 12, 2)->nullable()->after('total_kg');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->dropColumn('rate_per_cylinder');
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('rate_type');
        });
    }
};
