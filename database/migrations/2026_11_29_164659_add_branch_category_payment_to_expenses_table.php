<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expenses per branch, with a category and how it was paid.
 * branch_id = null means a general expense (not for one branch).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained('branches');
            $table->string('category', 100)->default('Miscellaneous')->after('title')->index();
            $table->string('payment_method', 30)->default('cash')->after('expense_date');
            $table->string('reference_no')->nullable()->after('payment_method');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropIndex(['category']);
            $table->dropColumn(['category', 'payment_method', 'reference_no']);
        });
    }
};
