<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cylinders given by one branch to another. They become the other branch's cylinders; no money is involved.
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('to_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('cylinder_size_id')->constrained('cylinder_sizes')->restrictOnDelete();
            $table->unsignedSmallInteger('regulator_number');   // 20 or 22
            $table->enum('condition', ['filled', 'empty']);
            $table->unsignedInteger('quantity');
            $table->enum('status', ['sent', 'received', 'rejected', 'cancelled'])->default('sent')->index();
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete(); // who received / rejected / cancelled
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfers');
    }
};
