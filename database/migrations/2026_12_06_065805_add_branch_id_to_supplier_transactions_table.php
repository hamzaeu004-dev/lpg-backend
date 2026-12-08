<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which branch's cash a supplier payment came from (for the Day Book).
 * Old rows get the branch of their purchase; a payment made on its own stays empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_transactions', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('purchase_id')->constrained()->nullOnDelete();
        });

        DB::table('supplier_transactions')
            ->whereNotNull('purchase_id')
            ->update([
                'branch_id' => DB::raw('(select branch_id from purchases where purchases.id = supplier_transactions.purchase_id)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('supplier_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
