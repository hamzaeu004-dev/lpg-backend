<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Daily committees: an installment every day, and a pot (parchi) after every round_days days */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('committees', function (Blueprint $table) {
            $table->renameColumn('start_month', 'start_date');
        });

        Schema::table('committees', function (Blueprint $table) {
            // Empty = monthly committee: one installment and one pot every month
            $table->unsignedSmallInteger('round_days')->nullable()->after('installment_amount');
        });
    }

    public function down(): void
    {
        Schema::table('committees', function (Blueprint $table) {
            $table->dropColumn('round_days');
            $table->renameColumn('start_date', 'start_month');
        });
    }
};
