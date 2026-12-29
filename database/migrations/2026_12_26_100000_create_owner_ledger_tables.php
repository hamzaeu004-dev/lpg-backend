<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The owner's personal loans. Until now they were saved only in the browser. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_ledger_parties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('uid')->unique();   // id made by the app, also used by the old browser data
            $table->string('name');
            $table->string('phone', 30)->nullable();
            $table->string('type', 10);                    // Borrowed | Lent
            $table->decimal('initial_amount', 14, 2);      // all money taken or given
            $table->decimal('total_returned', 14, 2)->default(0);
            $table->date('date');
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();                         // a deleted record stays here, hidden
        });

        Schema::create('owner_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained('owner_ledger_parties')->restrictOnDelete();
            $table->string('uid', 40);
            $table->string('txn_type', 20);
            $table->decimal('amount', 14, 2);
            $table->date('date');
            $table->string('payment_mode', 30)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->unique(['party_id', 'uid']);           // the same entry sent twice is saved once
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_ledger_entries');
        Schema::dropIfExists('owner_ledger_parties');
    }
};
