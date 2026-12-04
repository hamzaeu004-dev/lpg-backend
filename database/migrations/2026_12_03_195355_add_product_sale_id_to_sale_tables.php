<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link product lines, stock history and customer ledger rows to a product sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_product_items', function (Blueprint $table) {
            $table->foreignId('product_sale_id')->nullable()->after('gas_sale_id')->constrained('product_sales')->cascadeOnDelete();
        });

        Schema::table('product_stock_movements', function (Blueprint $table) {
            $table->foreignId('product_sale_id')->nullable()->after('gas_sale_id')->constrained('product_sales')->nullOnDelete();
        });

        Schema::table('customer_transactions', function (Blueprint $table) {
            $table->foreignId('product_sale_id')->nullable()->after('gas_sale_id')->constrained('product_sales')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_sale_id');
        });

        Schema::table('product_stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_sale_id');
        });

        Schema::table('sale_product_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_sale_id');
        });
    }
};
