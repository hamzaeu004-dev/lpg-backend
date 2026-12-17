<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Committee: every member pays the same installment each month and one member takes the whole pot,
 * so there are as many months as members. It is the owner's own money, not shop cash (not in the Day Book).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('committees', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('installment_amount', 12, 2);  // per member, per month
            $table->date('start_month');                   // first day of the first month
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One row = one share. A person with two shares has two rows.
        Schema::create('committee_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 30)->nullable();
            $table->unsignedSmallInteger('turn');          // the month this share takes the pot (1 = first month)
            // Filled when the pot is given
            $table->date('paid_out_on')->nullable();
            $table->decimal('paid_out_amount', 12, 2)->nullable();
            $table->string('paid_out_method', 30)->nullable();
            $table->string('paid_out_note')->nullable();
            $table->timestamps();

            $table->index(['committee_id', 'turn']);
        });

        // Money received. It always fills the oldest unpaid month first, so no month is saved here.
        Schema::create('committee_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('committee_member_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('payment_method', 30);
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('committee_payments');
        Schema::dropIfExists('committee_members');
        Schema::dropIfExists('committees');
    }
};
