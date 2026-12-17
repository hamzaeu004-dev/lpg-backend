<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parchun (loose gas) is sold only from sizes marked for parchun (commercial).
 * Some gas never comes out of an opened cylinder, so parchun_loss_kg (e.g. 3 kg)
 * is kept aside when it is opened. open_cylinders.loss_kg saves it per cylinder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cylinder_sizes', function (Blueprint $table) {
            $table->boolean('for_parchun')->default(false)->after('filled_value');
            $table->decimal('parchun_loss_kg', 8, 3)->default(0)->after('for_parchun');
        });

        Schema::table('open_cylinders', function (Blueprint $table) {
            $table->decimal('loss_kg', 8, 3)->default(0)->after('remaining_kg');
        });

        // Commercial sizes are used for parchun, with 3 kg kept aside
        DB::table('cylinder_sizes')->where('name', 'like', '%commercial%')
            ->update(['for_parchun' => true, 'parchun_loss_kg' => 3]);
    }

    public function down(): void
    {
        Schema::table('open_cylinders', function (Blueprint $table) {
            $table->dropColumn('loss_kg');
        });

        Schema::table('cylinder_sizes', function (Blueprint $table) {
            $table->dropColumn(['for_parchun', 'parchun_loss_kg']);
        });
    }
};
