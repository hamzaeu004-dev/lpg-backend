<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products sold inside a cylinder sale or a gas sale bill (regulator, pipe ...).
 * Each row belongs to one bill: sale_id (cylinder sale) or gas_sale_id (gas sale).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_product_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->nullable()->constrained('sales')->cascadeOnDelete();
            $table->foreignId('gas_sale_id')->nullable()->constrained('gas_sales')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('rate', 10, 2);              // sale price of one item on this bill
            $table->decimal('purchase_price', 12, 2);    // copied from the product, for profit later
            $table->decimal('total_price', 12, 2);       // quantity x rate
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_product_items');
    }
};
