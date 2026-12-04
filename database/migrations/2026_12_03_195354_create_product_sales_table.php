<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Product sale = only products sold (spare parts, regulator, pipe ...), no gas or cylinder.
     * customer_id is optional: empty = walk-in (pays in full), set = registered customer (unpaid part goes to their ledger).
     * The product lines are in sale_product_items (product_sale_id).
     */
    public function up(): void
    {
        Schema::create('product_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->unsignedInteger('invoice_seq');              // running number per branch
            $table->string('invoice_number')->unique();          // e.g. NB-P0001
            $table->date('sale_date');
            $table->decimal('total_amount', 12, 2);              // sum of product lines
            $table->decimal('paid_amount', 12, 2)->default(0);   // paid at the time of sale
            $table->string('payment_method', 30)->nullable();
            $table->string('reference_no')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['branch_id', 'invoice_seq']);
            $table->index(['branch_id', 'sale_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_sales');
    }
};
