<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vehicles of the business and everything spent on them (fuel, repair, documents, driver salary).
 * It is kept apart from the shop: nothing here goes into the Day Book, cash or the Expense page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('plate_number', 30)->unique();
            $table->string('type', 20);                       // truck, pickup, car, bike, other
            $table->string('driver_name')->nullable();
            $table->string('driver_phone', 30)->nullable();
            $table->decimal('purchase_price', 12, 2)->default(0);
            $table->date('purchase_date')->nullable();
            $table->string('note')->nullable();
            $table->boolean('status')->default(true);          // false = not in use any more
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('vehicle_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);                        // fuel, repair, document, salary, other
            $table->decimal('amount', 12, 2);
            $table->date('expense_date');
            $table->string('title', 100)->nullable();          // repair work, or the document name (Token tax...)
            $table->string('vendor', 100)->nullable();         // mechanic / shop
            $table->decimal('litres', 10, 2)->nullable();      // fuel only
            $table->unsignedInteger('meter_reading')->nullable(); // km on the meter, fuel only
            $table->date('expires_on')->nullable();            // document only
            $table->string('salary_month', 7)->nullable();     // salary only: 2026-12
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vehicle_id', 'expense_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_expenses');
        Schema::dropIfExists('vehicles');
    }
};
