<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each customer belongs to one branch. A branch user only sees their branch's customers.
 * Existing customers get the branch of their first sale / payment; with no history it stays empty
 * (admin can set it from the customer form).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained('branches');
            $table->index(['branch_id', 'status']);
        });

        // Backfill: the branch of the oldest entry in the customer's history
        $sources = [
            ['customer_transactions', 'transaction_date'],
            ['sales', 'sale_date'],
            ['gas_sales', 'sale_date'],
            ['product_sales', 'sale_date'],
        ];

        foreach (DB::table('customers')->whereNull('branch_id')->pluck('id') as $customerId) {
            $branchId = null;
            $oldest = null;

            foreach ($sources as [$table, $dateColumn]) {
                $row = DB::table($table)
                    ->where('customer_id', $customerId)
                    ->whereNotNull('branch_id')
                    ->orderBy($dateColumn)
                    ->orderBy('id')
                    ->first(['branch_id', $dateColumn]);

                if ($row && ($oldest === null || $row->{$dateColumn} < $oldest)) {
                    $oldest = $row->{$dateColumn};
                    $branchId = $row->branch_id;
                }
            }

            if ($branchId) {
                DB::table('customers')->where('id', $customerId)->update(['branch_id' => $branchId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign(['branch_id']); // first: MySQL needs the index while the foreign key exists
            $table->dropIndex(['branch_id', 'status']);
            $table->dropColumn('branch_id');
        });
    }
};
