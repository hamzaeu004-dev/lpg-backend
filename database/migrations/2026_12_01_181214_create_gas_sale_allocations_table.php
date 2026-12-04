<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which open cylinder(s) a gas sale took its gas from, and how many kg from each.
 * Needed so editing or deleting a gas sale puts the gas back into the right cylinder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gas_sale_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gas_sale_id')->constrained('gas_sales')->cascadeOnDelete();
            $table->foreignId('open_cylinder_id')->constrained('open_cylinders');
            $table->decimal('quantity_kg', 10, 3);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gas_sale_allocations');
    }
};
