<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash that is not a sale, payment or expense: taken from / given to a person, home or the bank,
 * or moved from one branch to another. Only counted in the Day Book, never in profit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();             // transfer: the branch that gives
            $table->foreignId('to_branch_id')->nullable()->constrained('branches')->restrictOnDelete(); // transfer only
            $table->string('kind', 20);                    // in | out | transfer
            $table->string('party', 20)->nullable();       // person | home | bank (empty for a transfer)
            $table->string('person_name')->nullable();     // only when party = person
            $table->decimal('amount', 12, 2);
            $table->date('entry_date');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'entry_date']);
            $table->index(['to_branch_id', 'entry_date']);
            $table->index('person_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_entries');
    }
};
