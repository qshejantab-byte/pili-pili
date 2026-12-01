<?php

use App\Services\Pricing\SponsorCorrection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4b: automatic MTN MoMo and Pesapal (card) payments, provider refunds, reconciliation incidents, and the
 * correction of the phase 6 sponsor assumption (sponsors are attribution only; the venue absorbs promotions).
 *
 * The payments table stays the authority for money: a provider transaction only ever moves a payment through
 * PaymentService (confirm / fail), which applies it to the bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One external attempt per electronic payment.
        Schema::create('provider_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->enum('provider', ['mtn_momo', 'pesapal']);
            $table->enum('environment', ['sandbox', 'production']);
            // Ours: MTN X-Reference-Id / externalId, Pesapal "id" (merchant reference).
            $table->string('merchant_reference', 64)->unique();
            // Theirs: MTN X-Reference-Id again (the status key), Pesapal order_tracking_id.
            $table->string('provider_reference', 100)->nullable();
            // The settled transaction: MTN financialTransactionId, Pesapal confirmation_code.
            $table->string('financial_reference', 100)->nullable();
            $table->unsignedInteger('amount');
            $table->char('currency', 3);
            $table->string('payer', 30)->nullable();
            $table->string('payment_method', 50)->nullable(); // what Pesapal reports (Visa, MTNRW…)
            $table->string('redirect_url', 500)->nullable();
            $table->enum('state', ['created', 'submitted', 'pending', 'successful', 'failed', 'reversed', 'mismatch', 'error']);
            $table->string('provider_status', 40)->nullable();
            $table->string('reason', 255)->nullable();
            $table->unsignedSmallInteger('checks')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->json('last_response')->nullable(); // sanitised: no tokens, no keys
            $table->timestamps();
            $table->unique(['provider', 'provider_reference']);
            $table->unique(['provider', 'financial_reference']);
            $table->index(['state', 'next_check_at']);
        });

        Schema::create('provider_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_reversal_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->enum('provider', ['mtn_momo', 'pesapal']);
            $table->unsignedInteger('amount');
            $table->enum('state', ['requested', 'completed', 'failed']);
            $table->string('provider_message', 255)->nullable();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            // Pesapal allows one refund request per payment; the generated column enforces it in the database.
            $table->unsignedBigInteger('one_per_payment')->nullable()->storedAs("IF(provider = 'pesapal', payment_id, NULL)");
            $table->unique('one_per_payment');
        });

        Schema::create('reconciliation_incidents', function (Blueprint $table) {
            $table->id();
            $table->enum('provider', ['mtn_momo', 'pesapal']);
            $table->foreignId('provider_transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('reference', 100)->nullable();
            $table->json('evidence');
            $table->enum('status', ['open', 'resolved']);
            $table->string('resolution', 30)->nullable();
            $table->string('resolution_note', 255)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            // The same problem on the same transaction is raised once, however many callbacks report it.
            $table->unique(['provider_transaction_id', 'kind']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('accounting_corrections', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);
            $table->date('business_date')->nullable();
            $table->string('summary', 255);
            $table->json('details');
            $table->timestamp('created_at');
            $table->unique(['kind', 'business_date']);
        });

        DB::statement("ALTER TABLE payment_reversals MODIFY refund_status ENUM('cash_returned', 'refund_due', 'refund_requested', 'refund_failed', 'refunded') NOT NULL");

        app(SponsorCorrection::class)->record(); // documented, never rewriting lines or closed days
    }

    public function down(): void
    {
        DB::statement("UPDATE payment_reversals SET refund_status = 'refund_due' WHERE refund_status IN ('refund_requested', 'refund_failed')");
        DB::statement("ALTER TABLE payment_reversals MODIFY refund_status ENUM('cash_returned', 'refund_due', 'refunded') NOT NULL");
        Schema::dropIfExists('accounting_corrections');
        Schema::dropIfExists('reconciliation_incidents');
        Schema::dropIfExists('provider_refunds');
        Schema::dropIfExists('provider_transactions');
    }
};
