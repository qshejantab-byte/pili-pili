<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moving an open order to another (free) table: one permanent row per move, with who, when and why.
 * The order itself only changes its dining_table_id; nothing else is copied or rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->foreignId('to_table_id')->constrained('dining_tables')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reason', 255);
            $table->date('business_date');
            $table->uuid('client_uuid')->unique();
            $table->timestamp('created_at');
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_transfers');
    }
};
