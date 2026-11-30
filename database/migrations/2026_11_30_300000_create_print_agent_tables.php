<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3: Local Agent, leasing and printer health (POS_REBUILD_PLAN.md §2, §5 step 4, §5.1).
 *
 * - agents: venue print services. They authenticate with a Sanctum token (personal_access_tokens).
 * - print_jobs: lease (token + expiry), retry time (available_at), dead and reroute bookkeeping.
 * - printer_statuses: the latest health probe of each printer, reported by an agent.
 * - printers.codepage: the character table used for accents (é, è, à, ç…).
 * - A ticket moved to another printer is a new job pointing at its origin (origin_job_id). The phase 2
 *   rule "one job per send batch, printer and copy" now applies to Send/reprint jobs only; moved copies
 *   are unique per origin and printer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('version', 20)->nullable();
            $table->string('hostname', 120)->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('outbox_pending')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::table('printers', function (Blueprint $table) {
            $table->string('codepage', 10)->default('cp858')->after('paper_mm');
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->timestamp('available_at')->nullable()->after('status');
            $table->uuid('lease_token')->nullable()->after('lease_until');
            $table->foreignId('leased_by')->nullable()->after('lease_token')->constrained('agents')->restrictOnDelete();
            $table->timestamp('dead_at')->nullable()->after('printed_at');
            $table->foreignId('rerouted_to_job_id')->nullable()->after('dead_at')->constrained('print_jobs')->restrictOnDelete();
            $table->foreignId('origin_job_id')->nullable()->after('rerouted_to_job_id')->constrained('print_jobs')->restrictOnDelete();
            $table->index(['status', 'available_at']);
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->string('send_guard', 40)->nullable()->storedAs("IF(origin_job_id IS NULL AND send_batch_id IS NOT NULL, CONCAT(send_batch_id, ':', printer_id, ':', copy_no), NULL)");
            $table->unique('send_guard');
            $table->unique(['origin_job_id', 'printer_id']);
            $table->index('send_batch_id'); // keeps the foreign key indexed once the old composite unique is gone
            $table->dropUnique(['send_batch_id', 'printer_id', 'copy_no']);
        });

        Schema::create('printer_statuses', function (Blueprint $table) {
            $table->foreignId('printer_id')->primary()->constrained()->cascadeOnDelete();
            $table->enum('state', ['online', 'offline', 'paper_out', 'unknown'])->default('unknown');
            $table->string('detail', 255)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('last_online_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printer_statuses');

        // Foreign keys first: MySQL refuses to drop an index a foreign key still uses.
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropForeign(['origin_job_id']);
            $table->dropForeign(['rerouted_to_job_id']);
            $table->dropForeign(['leased_by']);
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->unique(['send_batch_id', 'printer_id', 'copy_no']);
            $table->dropIndex(['send_batch_id']);
            $table->dropUnique(['origin_job_id', 'printer_id']);
            $table->dropUnique(['send_guard']);
            $table->dropIndex(['status', 'available_at']);
            $table->dropColumn(['send_guard', 'available_at', 'lease_token', 'leased_by', 'dead_at', 'rerouted_to_job_id', 'origin_job_id']);
        });

        Schema::table('printers', function (Blueprint $table) {
            $table->dropColumn('codepage');
        });

        Schema::dropIfExists('agents');
    }
};
