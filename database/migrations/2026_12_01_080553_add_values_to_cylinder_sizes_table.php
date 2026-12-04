<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Value of one cylinder of this size, used to show the money value of the stock (assets).
 * empty_value  = value of one empty cylinder (the cylinder body)
 * filled_value = value of one filled cylinder (cylinder + gas)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cylinder_sizes', function (Blueprint $table) {
            $table->decimal('empty_value', 12, 2)->default(0)->after('weight');
            $table->decimal('filled_value', 12, 2)->default(0)->after('empty_value');
        });
    }

    public function down(): void
    {
        Schema::table('cylinder_sizes', function (Blueprint $table) {
            $table->dropColumn(['empty_value', 'filled_value']);
        });
    }
};
