<?php

namespace App\Services\Stock;

use App\Models\Item;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Qty;
use App\Support\StockUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recipes (stock.recipes): what ONE unit of a menu item uses. Saving makes a new version; old versions stay, so
 * past deductions keep their explanation. Sends after the save use the new version; earlier sends keep theirs.
 * A product sold as it is (a bottle of Primus) is a one-line recipe: 1 bottle.
 */
final class RecipeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<array{stock_item_id: int, quantity: string, unit: string}>  $lines  empty = the item no longer uses stock
     */
    public function save(User $actor, Item $item, array $lines): ?RecipeVersion
    {
        $stock = StockItem::query()->whereKey(array_column($lines, 'stock_item_id'))->get()->keyBy('id');
        $wanted = [];
        foreach ($lines as $i => $line) {
            $stockItem = $stock[$line['stock_item_id']] ?? null;
            if ($stockItem === null || ! $stockItem->active) {
                throw ValidationException::withMessages(["lines.{$i}.stock_item_id" => __('pos.stock.item_unavailable')]);
            }
            if (! StockUnits::canConvert($line['unit'], $stockItem->unit)) {
                throw ValidationException::withMessages(["lines.{$i}.unit" => __('pos.stock.unit_mismatch', ['units' => implode(', ', StockUnits::compatible($stockItem->unit))])]);
            }
            try {
                $milli = Qty::parse($line['quantity'], $line['unit']);
            } catch (\InvalidArgumentException) {
                $milli = 0;
            }
            if ($milli <= 0) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => __('pos.stock.quantity_invalid')]);
            }
            $wanted[$stockItem->id] = ['stock_item_id' => $stockItem->id, 'quantity' => Qty::toDb($milli), 'unit' => $line['unit']];
        }
        ksort($wanted);

        return DB::transaction(function () use ($actor, $item, $wanted, $stock) {
            $item = Item::query()->lockForUpdate()->findOrFail($item->id);
            $current = $item->recipe_version_id ? RecipeVersion::with('lines.stockItem')->find($item->recipe_version_id) : null;
            $currentLines = $current ? $current->lines->map(fn ($l) => [...$l->only(['stock_item_id', 'quantity', 'unit']), 'name' => $l->stockItem->name])->all() : [];
            $newLines = array_map(fn ($l) => [...$l, 'name' => $stock[$l['stock_item_id']]->name], array_values($wanted));
            $amounts = fn (array $lines) => collect($lines)->mapWithKeys(fn ($l) => [$l['stock_item_id'] => Qty::fromDb($l['quantity'])])->sortKeys()->all();
            if ($amounts($currentLines) === $amounts($newLines)) {
                return $current; // the same quantities (perhaps typed in another unit): no new version
            }
            [$before, $after] = [$this->describe($currentLines), $this->describe($newLines)];

            $version = null;
            if ($wanted !== []) {
                $version = RecipeVersion::create([
                    'item_id' => $item->id, 'created_by' => $actor->id,
                    'version' => (int) RecipeVersion::where('item_id', $item->id)->max('version') + 1,
                ]);
                $version->lines()->createMany(array_values($wanted));
            }
            $item->forceFill(['recipe_version_id' => $version?->id, 'track_stock' => $version !== null])->save();
            $this->audit->record($version ? 'recipe.saved' : 'recipe.removed', $item, ['lines' => $before], ['lines' => $after], ['version' => $version?->version]);

            return $version;
        });
    }

    /** "Beef: 200 g" lines, for the audit log and for comparing two recipes. */
    private function describe(array $lines): array
    {
        usort($lines, fn ($a, $b) => $a['stock_item_id'] <=> $b['stock_item_id']);

        return array_map(fn ($l) => "{$l['name']}: ".Qty::format(Qty::fromDb($l['quantity']), $l['unit'])." {$l['unit']}", $lines);
    }
}
