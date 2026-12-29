<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other things the business owns (furniture, machines, land...). Only a record of their value:
 * nothing here goes into cash, the Day Book or expenses. Cylinders and vehicles are not saved here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('category', 50)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_value', 12, 2);               // value of one
            $table->date('purchase_date')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};
