<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2: table assignment, orders, draft → sent lines, send batches and print jobs
 * (POS_REBUILD_PLAN.md §4 "Tables", "Orders", "Printing"; §5 workflows 1–4).
 *
 * Integrity rules enforced by the database itself:
 * - a table has at most one current waiter (current_guard),
 * - a table has at most one active (open/billed) order (active_guard),
 * - order numbers are unique per business date,
 * - every client-generated id (client_uuid) is unique, so a retried request can never record twice,
 * - one print job per printer per send batch per copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('table_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_table_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('current_guard')->nullable()->storedAs('IF(ended_at IS NULL, dining_table_id, NULL)');
            $table->unique('current_guard');
            $table->index(['user_id', 'ended_at']);
        });

        Schema::create('order_counters', function (Blueprint $table) {
            $table->date('business_date')->primary();
            $table->unsignedInteger('last_number')->default(0);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->date('business_date');
            $table->unsignedInteger('number');
            $table->foreignId('dining_table_id')->constrained()->restrictOnDelete();
            $table->foreignId('waiter_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->enum('status', ['open', 'billed', 'paid', 'void'])->default('open');
            $table->uuid('client_uuid')->nullable()->unique();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('active_guard')->nullable()->storedAs("IF(status IN ('open', 'billed'), dining_table_id, NULL)");
            $table->unique('active_guard');
            $table->unique(['business_date', 'number']);
            $table->index(['status', 'waiter_id']);
        });

        Schema::create('send_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('client_uuid')->unique();
            $table->timestamp('sent_at');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('item_name', 80);
            $table->unsignedSmallInteger('qty');
            $table->string('note', 120)->nullable();
            $table->unsignedInteger('base_price');
            $table->unsignedInteger('unit_price');
            $table->foreignId('price_overridden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('status', ['draft', 'sent', 'void'])->default('draft');
            $table->foreignId('send_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('added_by')->constrained('users')->restrictOnDelete();
            $table->uuid('client_uuid')->unique();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'status']);
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('printer_id')->constrained()->restrictOnDelete();
            $table->enum('kind', ['order', 'bill', 'receipt', 'test']);
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('send_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('copy_no')->default(0);
            $table->json('payload');
            $table->enum('status', ['queued', 'sending', 'printed', 'dead', 'cancelled'])->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('lease_until')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['send_batch_id', 'printer_id', 'copy_no']);
            $table->index(['printer_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('send_batches');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('order_counters');
        Schema::dropIfExists('table_assignments');
    }
};
