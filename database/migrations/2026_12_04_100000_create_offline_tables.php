<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: offline operation (POS_REBUILD_PLAN.md §2.1).
 * - devices: POS devices allowed to talk to the venue agent on the LAN (key stored as a SHA-256 hash).
 * - sync_operations: every operation the agent replays, recorded exactly once by its op_id, with the result.
 * - sync_refs: which cloud record an offline uuid became (orders, lines, bills, payments).
 * - agents: what the agent still has to send, so the day close and shift close can wait for it.
 * - settings.agent_lan_url: the address devices use to reach the agent when the internet is down.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->char('key_hash', 64);
            $table->foreignId('registered_by')->constrained('users')->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sync_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('op_id')->unique();
            $table->foreignId('agent_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->nullable(); // kept even if the user is unknown to the cloud
            $table->unsignedBigInteger('sequence');
            $table->string('type', 30);
            $table->json('payload');
            $table->dateTime('occurred_at'); // venue time when it happened, never the sync time
            $table->date('business_date');
            $table->enum('status', ['applied', 'conflict', 'rejected', 'dismissed']);
            $table->string('conflict', 40)->nullable();
            $table->string('message', 255)->nullable();
            $table->json('result')->nullable();
            $table->json('notes')->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution_note', 255)->nullable();
            $table->timestamps();
            $table->index(['status', 'business_date']);
            $table->index(['agent_id', 'sequence']);
        });

        Schema::create('sync_refs', function (Blueprint $table) {
            $table->id();
            $table->enum('kind', ['order', 'line', 'bill', 'payment']);
            $table->uuid('uuid');
            $table->unsignedBigInteger('cloud_id');
            $table->timestamp('created_at');
            $table->unique(['kind', 'uuid']);
        });

        Schema::table('agents', function (Blueprint $table) {
            $table->unsignedInteger('offline_pending')->default(0);
            $table->unsignedInteger('offline_failed')->default(0);
            $table->date('offline_oldest_date')->nullable();
            $table->timestamp('last_sync_at')->nullable();
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->string('agent_lan_url', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('agent_lan_url'));
        Schema::table('agents', fn (Blueprint $table) => $table->dropColumn(['offline_pending', 'offline_failed', 'offline_oldest_date', 'last_sync_at']));
        Schema::dropIfExists('sync_refs');
        Schema::dropIfExists('sync_operations');
        Schema::dropIfExists('devices');
    }
};
