<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            // "{page}.{action}", e.g. cylinder-sales.create
            $table->string('key')->unique();
            $table->string('page');        // cylinder-sales
            $table->string('page_label');  // Cylinder Sale (for the permission table in the app)
            $table->string('action');      // view / create / update / delete
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
