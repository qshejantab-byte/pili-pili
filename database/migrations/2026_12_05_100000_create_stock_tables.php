<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8: stock (POS_REBUILD_PLAN.md §6). See docs/STOCK.md.
 * - stock_items: everything the venue counts (ingredients and products sold as they are). balance is a running
 *   total kept in the item's base unit (g, ml, pcs, bottle, pack, portion); it always equals the sum of its movements.
 * - recipe_versions / recipe_lines: what one unit of a menu item uses. Versions are never edited, only replaced,
 *   so every past deduction can still be explained. items.recipe_version_id points at the current one.
 * - stock_movements: the ledger. Never edited or deleted; a correction is a new movement. source_key makes each
 *   Send line, void and manual entry post exactly once, even when a request or an offline operation is replayed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('unit', 10); // the unit people count in (kg, L, bottle…); see App\Support\StockUnits
            $table->decimal('balance', 15, 3)->default(0); // base unit
            $table->decimal('min_level', 15, 3)->nullable(); // base unit; null = no low-stock alert
            $table->timestamp('counted_at')->nullable(); // first opening balance or count; null = level not known yet
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('version');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['item_id', 'version']);
        });

        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_item_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 15, 3); // base unit, for one unit of the menu item
            $table->string('unit', 10); // the unit it was entered in, for display
            $table->unique(['recipe_version_id', 'stock_item_id']); // an ingredient appears once per recipe
        });

        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('recipe_version_id')->nullable()->after('track_stock')->constrained()->restrictOnDelete();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_item_id')->constrained()->restrictOnDelete();
            $table->enum('type', ['opening', 'receive', 'sale', 'void_return', 'waste', 'adjust', 'count']);
            $table->decimal('quantity', 15, 3); // what the movement is about, signed (−200 g sold, +5 kg received)
            $table->decimal('balance_change', 15, 3); // what it did to the balance; differs only when already counted (see docs)
            $table->decimal('balance_before', 15, 3);
            $table->decimal('balance_after', 15, 3);
            $table->string('entered', 40)->nullable(); // as typed, e.g. "2.5 kg"
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('send_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_item_void_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('recipe_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('counted_in_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
            $table->string('reference', 80)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->dateTime('occurred_at');
            $table->string('source_key', 100)->unique();
            $table->timestamp('created_at')->useCurrent(); // real time of recording (occurred_at may be earlier, offline)
            $table->index(['stock_item_id', 'occurred_at']);
            $table->index(['business_date', 'type']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_balance_check CHECK (balance_after = balance_before + balance_change)');
            DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_sign_check CHECK (
                (type = 'sale' AND quantity < 0) OR (type IN ('receive', 'void_return') AND quantity > 0)
                OR (type = 'waste' AND quantity < 0) OR type IN ('opening', 'adjust', 'count'))");
            DB::statement('ALTER TABLE recipe_lines ADD CONSTRAINT recipe_lines_quantity_check CHECK (quantity > 0)');
        }

        // Stock tracking now follows the recipe (track_stock = has a recipe); nothing had a recipe before.
        DB::table('items')->update(['track_stock' => false]);
        Permission::syncCatalog(); // adds stock.manage and stock.recipes
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recipe_version_id');
        });
        Schema::dropIfExists('recipe_lines');
        Schema::dropIfExists('recipe_versions');
        Schema::dropIfExists('stock_items');
        DB::table('permissions')->whereIn('key', ['stock.manage', 'stock.recipes'])->delete();
    }
};
