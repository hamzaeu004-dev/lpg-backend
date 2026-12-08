<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gas sale = walk-in brings their own cylinder and buys loose gas by kg (e.g. 0.5, 1, 5 kg).
     * customer_id is optional: empty = unregistered walk-in (pays in full),
     * set = registered customer (unpaid part goes to their ledger).
     */
    public function up(): void
    {
        Schema::create('gas_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->unsignedInteger('invoice_seq');              // running number per branch
            $table->string('invoice_number')->unique();          // e.g. NB-G0001
            $table->date('sale_date');
            $table->decimal('quantity_kg', 10, 3);               // gas sold in kg (allows 0.5 kg)
            $table->decimal('rate', 10, 2);                      // price per kg
            $table->decimal('total_amount', 12, 2);              // quantity_kg x rate
            $table->decimal('paid_amount', 12, 2)->default(0);   // paid at the time of sale
            $table->string('payment_method', 30)->nullable();
            $table->string('reference_no')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'invoice_seq']);
            $table->index(['branch_id', 'sale_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gas_sales');
    }
};
