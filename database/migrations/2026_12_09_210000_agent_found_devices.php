<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each print service found on its PC (printers installed in Windows, USB and Bluetooth COM ports),
 * so a manager picks a printer from a list instead of typing its name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->json('devices')->nullable();
            $table->timestamp('devices_found_at')->nullable();
            // Set by "Find printers": the print service looks again at its next heartbeat.
            $table->timestamp('devices_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn(['devices', 'devices_found_at', 'devices_requested_at']);
        });
    }
};
