<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Void workflow (2026-12-07):
 * - a reason typed by the staff member when no listed reason fits: void_reason_id is then empty;
 * - "back to stock" or "wasted" is asked only for an item with counted stock: disposition is empty otherwise.
 * Existing voids keep their values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_item_voids', function (Blueprint $table) {
            $table->foreignId('void_reason_id')->nullable()->change();
            $table->enum('disposition', ['return_to_stock', 'waste'])->nullable()->change();
        });
    }

    public function down(): void
    {
        // Only possible while every void still has a listed reason and a disposition.
        Schema::table('order_item_voids', function (Blueprint $table) {
            $table->foreignId('void_reason_id')->nullable(false)->change();
            $table->enum('disposition', ['return_to_stock', 'waste'])->nullable(false)->change();
        });
    }
};
