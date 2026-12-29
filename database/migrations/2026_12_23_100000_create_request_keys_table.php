<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved answers of POST requests that carry an X-Request-Id, so an entry sent twice
 * (slow internet, offline queue) is saved only once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('request_key', 64);
            $table->unsignedSmallInteger('status')->nullable();
            $table->longText('response')->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->unique(['user_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_keys');
    }
};
