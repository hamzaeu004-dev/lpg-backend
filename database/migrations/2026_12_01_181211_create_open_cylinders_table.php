<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shop cylinder opened to sell loose gas.
 * Opening it takes 1 filled cylinder out of stock; every gas sale reduces remaining_kg;
 * when it is empty (or marked empty) it goes back to stock as 1 empty cylinder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_cylinders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes');
            $table->unsignedSmallInteger('regulator_number');       // 20 or 22
            $table->decimal('total_kg', 10, 3);                     // gas when opened (size weight)
            $table->decimal('remaining_kg', 10, 3);                 // gas still inside
            $table->string('status', 10)->default('open');          // open | empty
            $table->date('opened_on');
            $table->date('closed_on')->nullable();                  // when it became empty
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('open_cylinders');
    }
};
