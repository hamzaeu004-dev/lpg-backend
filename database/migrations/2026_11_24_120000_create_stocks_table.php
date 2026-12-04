<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per branch + cylinder size + regulator: how many filled and empty cylinders it has.
     */
    public function up(): void
    {
        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes');
            $table->unsignedSmallInteger('regulator_number');   // 20 or 22
            $table->unsignedInteger('filled_quantity')->default(0);
            $table->unsignedInteger('empty_quantity')->default(0);
            $table->timestamps();

            // Only one row per branch + size + regulator
            $table->unique(['branch_id', 'cylinder_size_id', 'regulator_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocks');
    }
};
