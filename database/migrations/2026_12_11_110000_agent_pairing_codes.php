<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pairing codes for print stations (2026-12-11). A manager gets a short code in Printers; the installer on the venue PC
 * trades it for the station's key once, so nobody copies a key or a config file. Only a SHA-256 hash of the code is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->char('pairing_code_hash', 64)->nullable()->unique();
            $table->timestamp('pairing_expires_at')->nullable();
            $table->timestamp('paired_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropUnique(['pairing_code_hash']);
            $table->dropColumn(['pairing_code_hash', 'pairing_expires_at', 'paired_at']);
        });
    }
};
