<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A copy of every row that gets deleted, so it can be seen and brought back (Recycle Bin). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch')->index();      // everything removed by one delete click
            $table->string('model');
            $table->unsignedBigInteger('row_id');
            $table->longText('data');            // the row exactly as it was
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_records');
    }
};
