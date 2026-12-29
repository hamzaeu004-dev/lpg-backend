<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll: the staff and the money given to them (advance and salary).
 * A payment with a branch comes out of that branch's cash (Day Book).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches');
            $table->string('name', 100);
            $table->string('phone', 20)->nullable();
            $table->string('designation', 50)->nullable();
            $table->decimal('monthly_salary', 12, 2);
            $table->date('joined_on')->nullable();
            $table->string('note')->nullable();
            $table->boolean('status')->default(true);            // false = left the job
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('staff_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->foreignId('branch_id')->nullable()->constrained('branches');   // empty = not in the Day Book
            $table->string('type', 10);                                            // advance, salary
            $table->string('salary_month', 7)->nullable();                         // salary only: 2026-12
            $table->decimal('monthly_salary', 12, 2)->nullable();                  // salary only: rate of that month
            $table->decimal('amount', 12, 2);                                      // money actually paid
            $table->decimal('advance_deducted', 12, 2)->default(0);                // salary only
            $table->decimal('bonus', 12, 2)->default(0);                           // salary only
            $table->decimal('deduction', 12, 2)->default(0);                       // salary only (absent, fine)
            $table->date('payment_date');
            $table->string('payment_method', 30)->default('cash');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'payment_date']);
            $table->index(['staff_id', 'salary_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_payments');
        Schema::dropIfExists('staff');
    }
};
