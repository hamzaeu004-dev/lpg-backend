<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One transfer can have many kinds of cylinders.
 * The cylinder columns move from stock_transfers to stock_transfer_items (old transfers are copied first).
 */
return new class extends Migration
{
    private const COLUMNS = ['cylinder_size_id', 'regulator_number', 'condition', 'quantity'];

    public function up(): void
    {
        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes')->restrictOnDelete();
            $table->unsignedSmallInteger('regulator_number');   // 20 or 22
            $table->enum('condition', ['filled', 'empty']);
            $table->unsignedInteger('quantity');
        });

        DB::table('stock_transfer_items')->insertUsing(
            ['stock_transfer_id', ...self::COLUMNS],
            DB::table('stock_transfers')->select(['id', ...self::COLUMNS])
        );

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropForeign(['cylinder_size_id']);
            $table->dropColumn(self::COLUMNS);
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->foreignId('cylinder_size_id')->nullable()->after('to_branch_id')->constrained('cylinder_sizes')->restrictOnDelete();
            $table->unsignedSmallInteger('regulator_number')->nullable()->after('cylinder_size_id');
            $table->enum('condition', ['filled', 'empty'])->nullable()->after('regulator_number');
            $table->unsignedInteger('quantity')->nullable()->after('condition');
        });

        // First item goes back into its transfer; every other item becomes a transfer of its own
        foreach (DB::table('stock_transfer_items')->orderBy('id')->get()->groupBy('stock_transfer_id') as $transferId => $items) {
            $transfer = (array) DB::table('stock_transfers')->find($transferId);
            unset($transfer['id']);

            foreach ($items->values() as $index => $item) {
                $cylinder = collect((array) $item)->only(self::COLUMNS)->all();
                $index === 0
                    ? DB::table('stock_transfers')->where('id', $transferId)->update($cylinder)
                    : DB::table('stock_transfers')->insert([...$transfer, ...$cylinder]);
            }
        }

        Schema::dropIfExists('stock_transfer_items');
    }
};
