<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Does the customer use their own cylinders, or keep our cylinders (issued to them, maybe with a deposit)?
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            // own = customer's own cylinders, ours = we gave them our cylinders to keep
            $table->string('cylinder_ownership', 10)->default('own')->after('type')->index();
            // How many of our cylinders the customer keeps permanently (only for "ours")
            $table->unsignedInteger('issued_cylinders')->default(0)->after('cylinder_ownership');
            // Security deposit taken for those cylinders (Rs)
            $table->decimal('security_deposit', 12, 2)->default(0)->after('issued_cylinders');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['cylinder_ownership']);
            $table->dropColumn(['cylinder_ownership', 'issued_cylinders', 'security_deposit']);
        });
    }
};
