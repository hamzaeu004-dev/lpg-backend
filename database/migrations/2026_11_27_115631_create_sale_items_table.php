<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes');
            $table->unsignedSmallInteger('regulator_number');   // 20 or 22
            $table->unsignedInteger('quantity');                 // filled cylinders given to the customer
            $table->string('rate_type', 20);                     // per_kg or per_cylinder
            $table->decimal('rate', 10, 2);
            $table->decimal('weight', 8, 2);                     // gas per cylinder (kg), copied from size
            $table->decimal('total_kg', 12, 2);                  // quantity x weight
            $table->decimal('total_price', 12, 2);
            $table->unsignedInteger('empty_returned');           // empties received; quantity - empty_returned = pending
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_items');
    }
};
