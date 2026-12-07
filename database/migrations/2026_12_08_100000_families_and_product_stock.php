<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Families and products (owner decision, 2026-12-07): the back office has Families (categories) and Items only;
 * an item sold as it is (a drink, a packaged product) can carry its own stock quantity. Dishes have no stock.
 *
 * - items.stock_item_id: the item's own stock line, when it tracks stock (deducted through the same ledger, one
 *   unit per item sent).
 * - The "menu" level is no longer shown: every family moves into one menu, keeping its order. Nothing is deleted;
 *   families of a switched-off menu stay switched off, and a family name used in two menus gets the menu's name.
 * - Items that already sold one unit of one counted stock item (pcs, bottle, pack, portion) are linked to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->foreignId('stock_item_id')->nullable()->unique()->after('recipe_version_id')->constrained()->restrictOnDelete();
        });

        $menus = DB::table('menus')->orderBy('sort_order')->orderBy('id')->get();
        $keep = $menus->first()?->id; // none yet: Menu::defaultId() creates it when the first family is added
        DB::table('menus')->where('id', $keep)->update(['active' => true]);
        $order = 0;
        $names = [];
        foreach ($menus as $menu) {
            foreach (DB::table('categories')->where('menu_id', $menu->id)->orderBy('sort_order')->orderBy('id')->get() as $category) {
                $name = isset($names[mb_strtolower($category->name)]) ? mb_substr("{$category->name} ({$menu->name})", 0, 60) : $category->name;
                $names[mb_strtolower($name)] = true;
                DB::table('categories')->where('id', $category->id)->update([
                    'menu_id' => $keep, 'name' => $name, 'sort_order' => ++$order, 'active' => $category->active && $menu->active,
                ]);
            }
        }
        DB::table('menus')->where('id', '!=', $keep)->update(['active' => false]);

        // Items already selling exactly one counted unit of a stock line: that line is their own stock.
        $lines = DB::table('items')->join('recipe_lines', 'recipe_lines.recipe_version_id', '=', 'items.recipe_version_id')
            ->join('stock_items', 'stock_items.id', '=', 'recipe_lines.stock_item_id')
            ->whereIn('stock_items.unit', ['pcs', 'bottle', 'pack', 'portion'])->where('recipe_lines.quantity', 1)
            ->groupBy('items.id')->havingRaw('COUNT(*) = 1')->selectRaw('items.id AS item_id, MIN(stock_items.id) AS stock_item_id')->get();
        foreach ($lines as $line) {
            if (! DB::table('items')->where('stock_item_id', $line->stock_item_id)->exists()) {
                DB::table('items')->where('id', $line->item_id)->update(['stock_item_id' => $line->stock_item_id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_item_id');
        });
    }
};
