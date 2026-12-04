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
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->foreignId('branch_id')->constrained('branches');   // which branch received the gas
            $table->string('invoice_number')->unique();
            $table->date('purchase_date');
            $table->decimal('rate_per_kg', 10, 2);              // plant gas rate (one rate for all cylinders)
            $table->decimal('total_kg', 12, 2)->default(0);     // total gas in this purchase (kg)
            $table->decimal('total_amount', 12, 2)->default(0); // total_kg x rate_per_kg
            $table->text('description')->nullable();
            $table->string('status')->default('completed');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchases');
    }
};
