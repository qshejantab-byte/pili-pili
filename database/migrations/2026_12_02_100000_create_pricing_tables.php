<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6: sponsors, events and price rules (POS_REBUILD_PLAN.md §4 "Menu & pricing", §5 step 2).
 * A rule targets one item or one category and applies either during an event or in a weekly time window.
 * Order lines snapshot the rule that priced them, so editing a rule never changes history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sponsors', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('contact', 120)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            // Venue wall-clock time (Africa/Kigali). Half-open: starts_at ≤ t < ends_at.
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('note', 255)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['active', 'starts_at', 'ends_at']);
        });
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_end_after_start CHECK (ends_at > starts_at)');

        Schema::create('price_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->foreignId('item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('event_id')->nullable()->constrained()->restrictOnDelete();
            // Weekly window (when there is no event): ISO weekdays as a bitmask (Mon = 1 … Sun = 64),
            // wall-clock times; end < start means the window runs past midnight.
            $table->unsignedTinyInteger('days')->nullable();
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->enum('type', ['percent', 'fixed', 'price']);
            $table->unsignedInteger('value'); // percent in basis points; fixed and price in RWF
            $table->foreignId('sponsor_id')->nullable()->constrained()->restrictOnDelete();
            $table->smallInteger('priority')->default(0);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['active', 'item_id']);
            $table->index(['active', 'category_id']);
        });
        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_one_target CHECK ((item_id IS NULL) <> (category_id IS NULL))');
        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_event_or_window CHECK (
            (event_id IS NOT NULL AND days IS NULL AND start_time IS NULL AND end_time IS NULL AND valid_from IS NULL AND valid_until IS NULL)
            OR (event_id IS NULL AND days BETWEEN 1 AND 127 AND start_time IS NOT NULL AND end_time IS NOT NULL AND start_time <> end_time))');
        DB::statement('ALTER TABLE price_rules ADD CONSTRAINT price_rules_dates CHECK (valid_from IS NULL OR valid_until IS NULL OR valid_until >= valid_from)');
        DB::statement("ALTER TABLE price_rules ADD CONSTRAINT price_rules_percent CHECK (type <> 'percent' OR value BETWEEN 1 AND 10000)");

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('price_rule_id')->nullable()->after('price_overridden_by')->constrained()->restrictOnDelete();
            $table->foreignId('sponsor_id')->nullable()->after('price_rule_id')->constrained()->restrictOnDelete();
            // What the sponsor owes per unit (base − charged price); 0 when the price was set by hand.
            $table->unsignedInteger('sponsor_share')->default(0)->after('sponsor_id');
            // Frozen copy of the rule as it was when the line was priced.
            $table->json('pricing')->nullable()->after('sponsor_share');
        });
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_sponsor_share CHECK (sponsor_share <= base_price AND (sponsor_share = 0 OR sponsor_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE order_items DROP CHECK order_items_sponsor_share');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sponsor_id');
            $table->dropConstrainedForeignId('price_rule_id');
            $table->dropColumn(['sponsor_share', 'pricing']);
        });
        Schema::dropIfExists('price_rules');
        Schema::dropIfExists('events');
        Schema::dropIfExists('sponsors');
    }
};
