<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link ledger entries to a gas sale (for registered customers buying loose gas).
     */
    public function up(): void
    {
        Schema::table('customer_transactions', function (Blueprint $table) {
            $table->foreignId('gas_sale_id')->nullable()->after('sale_id')->constrained('gas_sales')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('gas_sale_id');
        });
    }
};
