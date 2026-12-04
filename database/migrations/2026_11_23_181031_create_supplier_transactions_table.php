<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
   public function up(): void
{
    Schema::create('supplier_transactions', function (Blueprint $table) {
        $table->id();
        $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();

        $table->foreignId('purchase_id')->nullable()->constrained()->nullOnDelete();

        $table->enum('type', ['debit', 'credit']);   
        $table->decimal('amount', 12, 2);
        $table->date('transaction_date');

        
        $table->string('payment_method', 30)->nullable();   
        $table->string('reference_no')->nullable();         

        $table->string('description')->nullable();
        $table->timestamps();

        
        $table->index(['supplier_id', 'transaction_date']);
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_transactions');
    }
};
