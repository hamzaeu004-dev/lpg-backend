<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Record only: which cylinder (size + regulator) the customer gave us as the empty in this row.
 * Empty = not set = same size and regulator as the cylinder sold.
 * Stock and pending empties are NOT calculated from this; they stay as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('empty_cylinder_size_id')->nullable()->after('empty_returned')->constrained('cylinder_sizes');
            $table->unsignedSmallInteger('empty_regulator_number')->nullable()->after('empty_cylinder_size_id');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('empty_cylinder_size_id');
            $table->dropColumn('empty_regulator_number');
        });
    }
};
