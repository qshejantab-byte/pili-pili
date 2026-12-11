<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Printers over USB and Bluetooth, and item-level printing (2026-12-09).
 *
 * printers.transport says how the printer is reached:
 *   network          raw TCP (ip + port, usually 9100), printed by any print service at the venue;
 *   usb_spooler      USB printer installed in Windows on the print-service PC (address = Windows printer name), raw bytes;
 *   usb_serial       USB printer that shows up as a COM port on the print-service PC (address = COM3);
 *   bluetooth_serial Bluetooth printer paired with the print-service PC, outgoing COM port (address = COM5);
 *   web_bluetooth    Bluetooth (BLE) printer paired with a phone or tablet, printed by that device from the app;
 *   web_usb          USB printer plugged into a phone or tablet (Android, OTG), printed by that device from the app.
 * printers.agent_id: the print service that owns a USB/Bluetooth printer (it is plugged into that PC).
 *   A network printer may leave it empty: any print service can print it.
 * print_jobs.leased_by_user: the staff device that holds a job for a phone/tablet printer.
 * print_jobs.request_uuid: makes a single-item reprint idempotent (a double tap prints once).
 * print_jobs.order_item_id: the one item a single-item reprint is for.
 * order_items.print_job_id: the ticket an item was sent on, so each item shows its own print status.
 * permission printers.device: may print on a printer connected to this phone or tablet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('printers', function (Blueprint $table) {
            $table->string('transport', 20)->default('network')->after('name');
            $table->string('ip', 45)->nullable()->change();
            $table->string('address', 120)->nullable()->after('port');
            $table->unsignedInteger('baud_rate')->nullable()->after('address');
            $table->foreignId('agent_id')->nullable()->after('baud_rate')->constrained('agents')->nullOnDelete();
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->foreignId('leased_by_user')->nullable()->after('leased_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_uuid')->nullable()->unique()->after('copy_no');
            $table->foreignId('order_item_id')->nullable()->after('send_batch_id')->constrained('order_items')->restrictOnDelete();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('print_job_id')->nullable()->after('send_batch_id')->constrained('print_jobs')->restrictOnDelete();
        });

        // The starter roles receive it once here, as they do at a new set-up. The Owner can change this in Roles.
        Permission::syncCatalog();
        $permission = DB::table('permissions')->where('key', 'printers.device')->value('id');
        foreach (DB::table('roles')->whereIn('name', ['Waiter', 'Cashier', 'Bartender', 'Manager'])->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'printers.device')->delete();

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('print_job_id');
        });
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_item_id');
            $table->dropUnique(['request_uuid']);
            $table->dropColumn('request_uuid');
            $table->dropConstrainedForeignId('leased_by_user');
        });
        Schema::table('printers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_id');
            $table->dropColumn(['transport', 'address', 'baud_rate']);
        });
        DB::table('printers')->whereNull('ip')->update(['ip' => DB::raw("CONCAT('0.0.', FLOOR(id / 256), '.', id % 256)")]);
        Schema::table('printers', function (Blueprint $table) {
            $table->string('ip', 45)->nullable(false)->change();
        });
    }
};
