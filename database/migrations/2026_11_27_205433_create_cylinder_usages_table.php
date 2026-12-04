<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop's filled cylinder used up for loose gas sales (walk-in gas).
     * Stock: filled - quantity, empty + quantity.
     */
    public function up(): void
    {
        Schema::create('cylinder_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes');
            $table->unsignedSmallInteger('regulator_number');   // 20 or 22
            $table->unsignedInteger('quantity');                 // usually 1
            $table->date('usage_date');
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cylinder_usages');
    }
};
