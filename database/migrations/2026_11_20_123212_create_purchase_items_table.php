<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')
                ->constrained('purchases')
                ->cascadeOnDelete();

            $table->foreignId('cylinder_size_id')
                ->constrained('cylinder_sizes');

            $table->unsignedSmallInteger('regulator_number');   // 20 ya 22

            $table->unsignedInteger('quantity');                 // kitne khaali cylinder refill karwaye
            $table->decimal('weight', 8, 2);                     // ek cylinder ki gas (kg), purchase ke waqt size se copy
            $table->decimal('total_kg', 12, 2);                  // quantity x weight
            $table->decimal('total_price', 12, 2);               // total_kg x rate_per_kg
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_items');
    }
};
