<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer brings back empty cylinders that were pending from earlier sales.
     * Pending per customer = (sold quantity - empty_returned at sale) - returns here.
     */
    public function up(): void
    {
        Schema::create('cylinder_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('branch_id')->constrained('branches');   // branch that received the empties
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes');
            $table->unsignedSmallInteger('regulator_number');          // 20 or 22
            $table->unsignedInteger('quantity');
            $table->date('return_date');
            $table->string('description')->nullable();
            $table->timestamps();

            // Short name: the default one is longer than MySQL's 64-character limit
            $table->index(['customer_id', 'cylinder_size_id', 'regulator_number'], 'cyl_returns_customer_size_reg_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cylinder_returns');
    }
};
