<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The main branch (head office): branch day books are sent here.
 * Its own Day Book is closed right there, not sent anywhere. The oldest branch becomes main.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('is_main')->default(false)->after('address');
        });

        $firstId = DB::table('branches')->min('id');
        if ($firstId) {
            DB::table('branches')->where('id', $firstId)->update(['is_main' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('is_main');
        });
    }
};
