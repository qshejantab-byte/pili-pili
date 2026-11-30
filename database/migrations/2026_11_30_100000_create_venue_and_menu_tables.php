<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1: venue setup and menu (POS_REBUILD_PLAN.md §4 "Venue setup", "Tables", "Menu & pricing", "Voids").
 *
 * Routing: each department sends its tickets to one printer (departments.printer_id), so one printer
 * can serve several departments and Send creates one job per printer. A printer may name a fallback.
 * Records that later orders point at are never hard-deleted while in use (restrict FKs); they are turned off instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->string('phone', 30)->nullable()->after('venue_name');
            $table->string('logo_path', 120)->nullable()->after('phone');
            $table->string('receipt_footer', 255)->nullable()->after('logo_path');
            $table->char('currency', 3)->default('RWF')->after('receipt_footer');
            $table->boolean('service_charge_enabled')->default(false)->after('currency');
            $table->decimal('service_charge_percent', 5, 2)->default(0)->after('service_charge_enabled');
            $table->boolean('service_charge_optional')->default(false)->after('service_charge_percent');
            $table->boolean('tips_enabled')->default(true)->after('service_charge_optional');
            $table->string('ticket_locale', 2)->default('en')->after('default_locale');
        });

        Schema::create('printers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('ip', 45);
            $table->unsignedSmallInteger('port')->default(9100);
            $table->unsignedTinyInteger('paper_mm')->default(80);
            $table->boolean('is_cashier')->default(false);
            $table->foreignId('fallback_printer_id')->nullable()->constrained('printers')->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['ip', 'port']);
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->foreignId('printer_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->string('name', 30)->unique();
            $table->string('area', 60)->nullable()->index();
            $table->unsignedTinyInteger('seats')->nullable();
            $table->enum('status', ['free', 'occupied', 'billed'])->default('free');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('menus', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['menu_id', 'name']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->unsignedInteger('base_price');
            $table->boolean('track_stock')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['category_id', 'name']);
        });

        Schema::create('void_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('void_reasons');
        Schema::dropIfExists('items');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('menus');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('printers');

        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn([
                'phone', 'logo_path', 'receipt_footer', 'currency', 'service_charge_enabled',
                'service_charge_percent', 'service_charge_optional', 'tips_enabled', 'ticket_locale',
            ]);
        });
    }
};
