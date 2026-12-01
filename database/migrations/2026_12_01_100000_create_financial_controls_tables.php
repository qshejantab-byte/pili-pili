<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: voids of sent items, payment reversals, paid-order amendments and day close
 * (POS_REBUILD_PLAN.md §5 steps 7 and 8).
 *
 * Nothing is ever edited or deleted: a void, a reversal, an amendment, a carry-over and a day close are
 * each a new permanent row. Counters kept on the original rows (order_items.voided_qty,
 * payments.reversed_total, bills.reversed_total) only grow, and CHECK constraints stop them from
 * exceeding what they count against, so the same quantity or amount can never be voided or reversed twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            // Hour (Kigali) at which a new business day starts; a bar open until 2 a.m. keeps selling "yesterday".
            $table->unsignedTinyInteger('day_starts_hour')->default(5)->after('idle_timeout_minutes');
        });

        DB::statement("ALTER TABLE orders MODIFY status ENUM('open', 'billed', 'paid', 'void', 'amending') NOT NULL DEFAULT 'open'");
        // Cash handed back from a drawer can exceed what that drawer took (e.g. a refund of an earlier shift's sale).
        DB::statement('ALTER TABLE shifts MODIFY expected_cash INT NULL');
        DB::statement("ALTER TABLE bills MODIFY origin ENUM('new', 'version', 'split', 'supplement', 'amendment') NOT NULL DEFAULT 'new'");

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('voided_qty')->default(0)->after('qty');
        });
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_voided_le_qty CHECK (voided_qty <= qty)');

        Schema::create('order_item_voids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('item_name', 80);
            $table->unsignedSmallInteger('qty');
            $table->unsignedInteger('unit_price');
            $table->unsignedInteger('amount');
            $table->foreignId('void_reason_id')->constrained()->restrictOnDelete();
            $table->string('reason', 80);
            $table->string('note', 255)->nullable();
            $table->enum('disposition', ['return_to_stock', 'waste']);
            $table->foreignId('amendment_id')->nullable();
            $table->foreignId('print_job_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('voided_by')->constrained('users')->restrictOnDelete();
            $table->date('business_date');
            $table->uuid('client_uuid')->unique();
            $table->timestamp('created_at');
            $table->index(['business_date', 'disposition']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('reversed_total')->default(0)->after('change_given');
            $table->date('business_date')->nullable()->after('confirmed_at');
            $table->index('business_date');
        });
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_reversed_le_amount CHECK (reversed_total <= amount)');
        // Business date of payments already confirmed (calendar date of confirmation).
        DB::statement('UPDATE payments SET business_date = DATE(confirmed_at) WHERE confirmed_at IS NOT NULL');

        Schema::table('bills', function (Blueprint $table) {
            $table->unsignedInteger('reversed_total')->default(0)->after('paid_total');
        });
        DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_reversed_le_paid CHECK (reversed_total <= paid_total)');

        Schema::create('order_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('original_bill_id')->constrained('bills')->restrictOnDelete();
            $table->foreignId('final_bill_id')->nullable()->constrained('bills')->restrictOnDelete();
            $table->enum('status', ['open', 'completed'])->default('open');
            $table->string('reason', 255);
            $table->unsignedInteger('original_total');
            $table->unsignedInteger('final_total')->nullable();
            $table->foreignId('started_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->uuid('client_uuid')->unique();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            // One open amendment per order at a time.
            $table->unsignedBigInteger('open_guard')->nullable()->storedAs("IF(status = 'open', order_id, NULL)");
            $table->unique('open_guard');
        });

        Schema::table('order_item_voids', function (Blueprint $table) {
            $table->foreign('amendment_id')->references('id')->on('order_amendments')->restrictOnDelete();
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('amendment_id')->nullable()->after('send_batch_id')->constrained('order_amendments')->restrictOnDelete();
        });

        Schema::create('payment_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('amendment_id')->nullable()->constrained('order_amendments')->restrictOnDelete();
            $table->enum('method', ['cash', 'momo', 'card']);
            $table->unsignedInteger('amount');
            $table->string('reason', 255);
            // Cash: handed back from the drawer at once. MoMo/card: the POS records the reversal; the money
            // goes back to the customer through the provider, outside the POS until phase 4b.
            $table->enum('refund_status', ['cash_returned', 'refund_due', 'refunded']);
            $table->string('refund_reference', 100)->nullable();
            $table->enum('refund_source', ['manual', 'provider'])->nullable();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('refunded_at')->nullable();
            $table->foreignId('reversed_by')->constrained('users')->restrictOnDelete();
            $table->date('business_date');
            $table->uuid('client_uuid')->unique();
            $table->timestamps();
            $table->index(['business_date', 'method']);
        });

        Schema::create('carry_overs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->date('from_date');
            $table->string('reason', 255);
            $table->unsignedInteger('outstanding');
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['order_id', 'from_date']);
        });

        Schema::create('day_closes', function (Blueprint $table) {
            $table->id();
            $table->date('business_date')->unique();
            $table->json('snapshot');
            $table->integer('cash_variance');
            $table->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $table->string('note', 255)->nullable();
            $table->uuid('client_uuid')->unique();
            $table->timestamp('closed_at');
        });

        Schema::create('day_close_addenda', function (Blueprint $table) {
            $table->id();
            $table->foreignId('day_close_id')->constrained()->restrictOnDelete();
            $table->string('note', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('day_close_addenda');
        Schema::dropIfExists('day_closes');
        Schema::dropIfExists('carry_overs');
        Schema::dropIfExists('payment_reversals');
        Schema::table('order_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('amendment_id'));
        Schema::table('order_item_voids', fn (Blueprint $table) => $table->dropForeign(['amendment_id']));
        Schema::dropIfExists('order_amendments');

        DB::statement('ALTER TABLE bills DROP CHECK bills_reversed_le_paid');
        Schema::table('bills', fn (Blueprint $table) => $table->dropColumn('reversed_total'));
        DB::statement('ALTER TABLE payments DROP CHECK payments_reversed_le_amount');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['business_date']);
            $table->dropColumn(['reversed_total', 'business_date']);
        });

        Schema::dropIfExists('order_item_voids');
        DB::statement('ALTER TABLE order_items DROP CHECK order_items_voided_le_qty');
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('voided_qty'));

        DB::statement("ALTER TABLE bills MODIFY origin ENUM('new', 'version', 'split', 'supplement') NOT NULL DEFAULT 'new'");
        DB::statement("ALTER TABLE orders MODIFY status ENUM('open', 'billed', 'paid', 'void') NOT NULL DEFAULT 'open'");
        DB::statement('ALTER TABLE shifts MODIFY expected_cash INT UNSIGNED NULL');
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('day_starts_hour'));
    }
};
