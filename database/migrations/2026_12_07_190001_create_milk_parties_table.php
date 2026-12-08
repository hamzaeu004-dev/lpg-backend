<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Milk customers (monthly account) and milk suppliers. Kept apart from the gas customers / suppliers.
        Schema::create('milk_parties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->enum('type', ['customer', 'supplier']);
            $table->string('name');
            $table->string('phone', 20)->nullable();
            $table->string('address')->nullable();
            $table->decimal('opening_balance', 12, 2)->default(0); // old dues from the paper register
            $table->boolean('status')->default(true);
            $table->timestamps();

            $table->index(['type', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milk_parties');
    }
};
