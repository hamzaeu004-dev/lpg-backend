<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sale prices, the same for every branch. A change adds a new row, so the newest row of an item
 * is its price now and the older rows are the history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cylinder_size_id')->nullable()->constrained()->cascadeOnDelete(); // empty = gas, price per kg
            $table->decimal('price', 12, 2);
            $table->decimal('cost', 12, 2)->nullable();   // purchase cost when this price was set
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_prices');
    }
};
