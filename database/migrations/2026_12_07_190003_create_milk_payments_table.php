<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // All milk money: paid with an entry (milk_entry_id set) or later from the ledger
        Schema::create('milk_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('milk_party_id')->nullable()->constrained('milk_parties')->restrictOnDelete(); // null = walk-in
            $table->foreignId('milk_entry_id')->nullable()->constrained('milk_entries')->restrictOnDelete();
            $table->enum('direction', ['in', 'out']); // in = from a customer, out = to a supplier
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('payment_method', 30)->default('cash');
            $table->string('reference_no')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milk_payments');
    }
};
