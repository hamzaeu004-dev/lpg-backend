<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every kg of milk that comes in or goes out. Stock = purchase - sale - waste.
        Schema::create('milk_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('milk_party_id')->nullable()->constrained('milk_parties')->restrictOnDelete(); // null = walk-in sale or waste
            $table->enum('kind', ['purchase', 'sale', 'waste']);
            $table->enum('milk_type', ['cow', 'buffalo']);
            $table->enum('shift', ['morning', 'evening'])->nullable();
            $table->date('entry_date');
            $table->decimal('quantity_kg', 10, 3);
            $table->decimal('rate', 10, 2)->default(0); // per kg
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['kind', 'branch_id', 'entry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milk_entries');
    }
};
