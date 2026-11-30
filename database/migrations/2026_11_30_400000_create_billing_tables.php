<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: bills, payments, receipts and shifts (POS_REBUILD_PLAN.md §4 "Billing", "Money control"; §5 steps 5, 6, 8).
 *
 * Integrity rules enforced by the database:
 * - amounts are unsigned integers in RWF (no cents, no floating point);
 * - bill numbers are unique per version; every client-generated id (client_uuid) is unique;
 * - a provider transaction reference can be recorded once per payment method (no double counting);
 * - one open shift per user; one receipt per bill.
 * Rows are never deleted: bills are superseded, payments end as confirmed/failed/cancelled/expired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->unsignedInteger('opening_float')->default(0);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('expected_cash')->nullable();
            $table->unsignedInteger('counted_cash')->nullable();
            $table->integer('variance')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('open_guard')->nullable()->storedAs("IF(status = 'open', user_id, NULL)");
            $table->unique('open_guard');
        });

        Schema::create('bill_counters', function (Blueprint $table) {
            $table->date('business_date')->primary();
            $table->unsignedInteger('last_number')->default(0);
        });

        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('number', 20);
            $table->unsignedSmallInteger('version')->default(1);
            $table->date('business_date');
            $table->enum('origin', ['new', 'version', 'split', 'supplement'])->default('new');
            $table->foreignId('origin_bill_id')->nullable()->constrained('bills')->restrictOnDelete();
            $table->enum('status', ['open', 'paid', 'superseded'])->default('open');
            $table->char('locale', 2)->default('en');
            $table->unsignedInteger('subtotal');
            $table->enum('discount_type', ['amount', 'percent'])->nullable();
            $table->unsignedInteger('discount_value')->nullable();
            $table->string('discount_reason', 120)->nullable();
            $table->foreignId('discount_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('discount')->default(0);
            $table->unsignedSmallInteger('service_charge_bp')->default(0);
            $table->boolean('service_charge_waived')->default(false);
            $table->unsignedInteger('service_charge')->default(0);
            $table->unsignedInteger('total');
            $table->unsignedInteger('paid_total')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('client_uuid')->nullable()->unique();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['number', 'version']);
            $table->index(['order_id', 'status']);
        });

        Schema::create('bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->string('item_name', 80);
            $table->string('note', 120)->nullable();
            $table->unsignedSmallInteger('qty');
            $table->unsignedInteger('unit_price');
            $table->unsignedInteger('line_total');
            $table->unique(['bill_id', 'order_item_id']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->enum('method', ['cash', 'momo', 'card']);
            $table->enum('status', ['pending', 'confirmed', 'failed', 'cancelled', 'expired']);
            $table->unsignedInteger('amount');
            $table->unsignedInteger('tip')->default(0);
            $table->unsignedInteger('tendered')->nullable();
            $table->unsignedInteger('change_given')->nullable();
            $table->string('payer_phone', 20)->nullable();
            $table->string('provider_reference', 100)->nullable();
            $table->enum('confirmation_source', ['cashier', 'manual', 'provider'])->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->uuid('client_uuid')->unique();
            $table->timestamps();
            $table->unique(['method', 'provider_reference']);
            $table->index(['bill_id', 'status']);
            $table->index(['shift_id', 'status']);
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->unique()->constrained()->restrictOnDelete();
            $table->json('payload');
            $table->timestamp('created_at');
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->foreignId('bill_id')->nullable()->after('send_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('receipt_id')->nullable()->after('bill_id')->constrained()->restrictOnDelete();
        });

        // New permission: confirming card and MoMo payments is separate from taking payments.
        if (Schema::hasTable('permissions') && ! DB::table('permissions')->where('key', 'payments.confirm')->exists()) {
            DB::table('permissions')->insert(['key' => 'payments.confirm', 'module' => 'payments', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('key', 'payments.confirm')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('user_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_id');
            $table->dropConstrainedForeignId('bill_id');
        });
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('bill_lines');
        Schema::dropIfExists('bills');
        Schema::dropIfExists('bill_counters');
        Schema::dropIfExists('shifts');
    }
};
