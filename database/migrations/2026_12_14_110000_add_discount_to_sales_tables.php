<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Discount in rupees on a bill. total_amount is what the customer has to pay, after the discount. */
return new class extends Migration
{
    private array $tables = ['sales', 'gas_sales', 'product_sales'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->decimal('discount', 12, 2)->default(0)->after('total_amount');
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('discount');
            });
        }
    }
};
