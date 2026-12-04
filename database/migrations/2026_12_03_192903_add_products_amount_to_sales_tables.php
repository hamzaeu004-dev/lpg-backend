<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * products_amount = part of the bill that is products (total_amount still is the full bill).
 * Stock movements remember which bill sold the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('products_amount', 12, 2)->default(0)->after('total_amount');
        });

        Schema::table('gas_sales', function (Blueprint $table) {
            $table->decimal('products_amount', 12, 2)->default(0)->after('total_amount');
        });

        Schema::table('product_stock_movements', function (Blueprint $table) {
            $table->foreignId('sale_id')->nullable()->after('note')->constrained('sales')->nullOnDelete();
            $table->foreignId('gas_sale_id')->nullable()->after('sale_id')->constrained('gas_sales')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('product_stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('gas_sale_id');
            $table->dropConstrainedForeignId('sale_id');
        });

        Schema::table('gas_sales', function (Blueprint $table) {
            $table->dropColumn('products_amount');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('products_amount');
        });
    }
};
