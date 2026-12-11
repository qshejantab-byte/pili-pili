<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print settings per device (2026-12-11), like a till's own peripheral settings.
 *
 * devices.print_mode   'cloud': the device only talks to the cloud; its tickets are printed by the venue's print stations.
 *                      'station': the device is the PC of a print station (the agent runs on it).
 * devices.agent_id     the print station this device is (print_mode 'station' only).
 * devices.receipt_printer_id  where bills and receipts from this device print. Empty: the venue's first cashier printer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('print_mode', 10)->default('cloud')->after('active');
            $table->foreignId('agent_id')->nullable()->after('print_mode')->constrained('agents')->nullOnDelete();
            $table->foreignId('receipt_printer_id')->nullable()->after('agent_id')->constrained('printers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_printer_id');
            $table->dropConstrainedForeignId('agent_id');
            $table->dropColumn('print_mode');
        });
    }
};
