<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cylinder sale to a registered customer (full cylinder exchange).
     */
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('customer_id')->constrained('customers');
            $table->unsignedInteger('invoice_seq');              // running number per branch: 1, 2, 3...
            $table->string('invoice_number')->unique();          // branch code + seq, e.g. NB-0001
            $table->date('sale_date');
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'invoice_seq']);
            $table->index(['branch_id', 'sale_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
