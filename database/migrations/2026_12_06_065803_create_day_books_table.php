<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Day Book: one row per branch per day, made when the branch closes the day and sends it.
 * Totals are saved at send time so the approved figures never change later.
 * Status: sent (waiting for the manager) -> approved, or review (sent back to the branch to fix).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('day_books', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('book_date');

            // Cash only (bank / wallet payments are kept apart in other_in / other_out)
            $table->decimal('opening_cash', 12, 2)->default(0);   // cash kept in the branch from the last day book
            $table->decimal('cash_in', 12, 2)->default(0);
            $table->decimal('cash_out', 12, 2)->default(0);
            $table->decimal('expected_cash', 12, 2)->default(0);  // opening + in - out
            $table->decimal('counted_cash', 12, 2)->default(0);   // counted by the branch user
            $table->decimal('difference', 12, 2)->default(0);     // counted - expected (minus = short)
            $table->decimal('other_in', 12, 2)->default(0);
            $table->decimal('other_out', 12, 2)->default(0);

            $table->decimal('handed_over', 12, 2)->default(0);    // cash given to the main branch
            $table->decimal('kept_cash', 12, 2)->default(0);      // cash left in the branch = next day's opening
            $table->text('reason')->nullable();                   // why counted cash does not match

            $table->string('status', 20)->default('sent');        // sent | review | approved
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();              // manager's note when sending back

            $table->timestamps();

            $table->unique(['branch_id', 'book_date']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('day_books');
    }
};
