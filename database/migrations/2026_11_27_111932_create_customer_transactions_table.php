<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer account (ledger).
     * debit  = sale bill (customer owes us more)
     * credit = payment received (customer owes us less)
     * Sale links (sale_id / gas_sale_id) are added with the sales tables in the next steps.
     */
    public function up(): void
    {
        Schema::create('customer_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('branch_id')->nullable()->constrained('branches');   // branch where the entry happened
            $table->enum('type', ['debit', 'credit']);
            $table->decimal('amount', 12, 2);
            $table->date('transaction_date');
            $table->string('payment_method', 30)->nullable();   // only for credit (payment) rows
            $table->string('reference_no')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'transaction_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_transactions');
    }
};
