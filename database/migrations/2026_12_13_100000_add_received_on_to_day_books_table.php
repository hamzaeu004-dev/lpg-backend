<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * received_on: the main branch day in which a branch's handed over cash is counted as Cash in.
 * Set when the manager approves. Books approved before this change stay empty, so old totals do not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('day_books', function (Blueprint $table) {
            $table->date('received_on')->nullable()->after('kept_cash')->index();
        });
    }

    public function down(): void
    {
        Schema::table('day_books', function (Blueprint $table) {
            $table->dropIndex(['received_on']);
            $table->dropColumn('received_on');
        });
    }
};
