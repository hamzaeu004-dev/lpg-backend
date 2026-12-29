<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An expense can belong to one trip (job) of the vehicle. Empty = a general expense of the vehicle. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_expenses', function (Blueprint $table) {
            $table->foreignId('vehicle_income_id')->nullable()->after('vehicle_id')->constrained('vehicle_incomes');
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vehicle_income_id');
        });
    }
};
