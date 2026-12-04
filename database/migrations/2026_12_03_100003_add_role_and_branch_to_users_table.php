<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A role that still has users cannot be deleted
            $table->foreignId('role_id')->nullable()->after('password')->constrained()->restrictOnDelete();
            // Empty = can work in every branch; set = only this branch
            $table->foreignId('branch_id')->nullable()->after('role_id')->constrained()->nullOnDelete();
            // Owner login: skips every permission check. Set only from the terminal, never from the API.
            $table->boolean('is_super_admin')->default(false)->after('branch_id');
            $table->boolean('status')->default(true)->after('is_super_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('role_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn(['is_super_admin', 'status']);
        });
    }
};
