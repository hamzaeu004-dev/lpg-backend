<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Today's sale rate per kg, filled in the sale form. Old bills keep their own rate.
        Schema::create('milk_rates', function (Blueprint $table) {
            $table->id();
            $table->enum('milk_type', ['cow', 'buffalo'])->unique();
            $table->decimal('sale_rate', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milk_rates');
    }
};
