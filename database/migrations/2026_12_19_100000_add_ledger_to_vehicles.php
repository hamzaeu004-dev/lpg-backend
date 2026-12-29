<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vehicle ledger: what a vehicle earns (also on udhaar) and which drawer the money goes in or out of.
 * Money with a branch is counted in that branch's Day Book. Expenses saved before this have no branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_expenses', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('vehicle_id')->constrained()->restrictOnDelete();
            $table->string('payment_method', 30)->default('cash')->after('amount');
        });

        // One job of a vehicle (trip, rent...). The money for it is in vehicle_receipts.
        Schema::create('vehicle_incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->date('income_date');
            $table->string('party_name', 100);
            $table->string('party_phone', 30)->nullable();
            $table->string('title')->nullable();               // the work: trip from .. to ..
            $table->decimal('total_amount', 12, 2);
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vehicle_id', 'income_date']);
        });

        Schema::create('vehicle_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_income_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('payment_method', 30);
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_receipts');
        Schema::dropIfExists('vehicle_incomes');
        Schema::table('vehicle_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn('payment_method');
        });
    }
};
