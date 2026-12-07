<?php

namespace App\Services\Stock;

use App\Models\Item;
use App\Models\StockItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Qty;
use App\Support\StockUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The stock of an item sold as it is (owner decision, 2026-12-07): a drink or packaged product has a quantity on
 * the item itself; dishes have none. Behind the scenes the item gets its own stock line and a one-line recipe
 * ("1 sold = 1 unit"), so Send, voids, offline sales, the ledger and the reports work exactly as before.
 */
final class ProductStock
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly RecipeService $recipes,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Applies the stock part of the item form: on (with unit, how much one item sold uses, alert level and, the
     * first time, the quantity in stock) or off. Turning it off keeps the stock line and its history; turning it on again continues it.
     *
     * @param  array{track: bool, unit?: ?string, per_sale?: ?string, quantity?: ?string, min_level?: ?string}  $data
     */
    public function apply(User $actor, Item $item, array $data): void
    {
        DB::transaction(function () use ($actor, $item, $data) {
            $item = Item::query()->with('category')->lockForUpdate()->findOrFail($item->id);
            $stock = $item->stock_item_id ? StockItem::query()->lockForUpdate()->find($item->stock_item_id) : null;

            if (! $data['track']) {
                if ($item->track_stock) {
                    $this->recipes->save($actor, $item, []);
                    $stock?->forceFill(['active' => false])->save();
                    $this->audit->record('item.stock_off', $item, ['track_stock' => true], ['track_stock' => false]);
                }

                return;
            }

            $unit = $data['unit'] ?? $stock?->unit ?? 'pcs';
            if ($stock && ! StockUnits::canConvert($stock->unit, $unit) && $stock->movements()->exists()) {
                throw ValidationException::withMessages(['stock.unit' => __('pos.products.unit_locked')]);
            }
            $min = $this->quantity($data['min_level'] ?? null, $unit, 'stock.min_level');
            $perSale = trim((string) ($data['per_sale'] ?? ''));
            $perSale = $perSale === '' ? '1' : $perSale; // one sold = 1 bottle, or 0.25 kg, 50 ml…
            if (! $this->quantity($perSale, $unit, 'stock.per_sale')) {
                throw ValidationException::withMessages(['stock.per_sale' => __('pos.stock.quantity_invalid')]);
            }
            $stock ??= StockItem::create(['name' => $this->freeName($item), 'unit' => $unit, 'created_by' => $actor->id]);
            $stock->forceFill(['unit' => $unit, 'min_level' => $min === null ? null : Qty::toDb($min), 'active' => true])->save();
            $item->forceFill(['stock_item_id' => $stock->id])->save();

            if (($data['quantity'] ?? null) !== null && $data['quantity'] !== '' && $stock->counted_at === null) {
                $this->quantity($data['quantity'], $unit, 'stock.quantity');
                $this->ledger->record($actor, $stock, ['type' => 'opening', 'quantity' => $data['quantity'], 'unit' => $unit, 'client_uuid' => (string) Str::uuid()]);
            }
            $wasOn = $item->track_stock;
            $this->recipes->save($actor, $item->refresh(), [['stock_item_id' => $stock->id, 'quantity' => $perSale, 'unit' => $unit]]);
            if (! $wasOn) {
                $this->audit->record('item.stock_on', $item, ['track_stock' => false], ['track_stock' => true, 'unit' => $unit, 'stock_item_id' => $stock->id]);
            }
        });
    }

    /** Keeps the stock line's name the same as the item's (when that name is free). */
    public function rename(Item $item): void
    {
        $stock = $item->stock_item_id ? StockItem::find($item->stock_item_id) : null;
        if ($stock && $stock->name !== $item->name && ! StockItem::where('name', $item->name)->exists()) {
            $stock->forceFill(['name' => $item->name])->save();
        }
    }

    private function freeName(Item $item): string
    {
        foreach ([$item->name, "{$item->name} ({$item->category->name})"] as $name) {
            if (! StockItem::where('name', $name)->exists()) {
                return mb_substr($name, 0, 80);
            }
        }

        return mb_substr("{$item->name} #{$item->id}", 0, 80);
    }

    private function quantity(?string $text, string $unit, string $field): ?int
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        try {
            $milli = Qty::parse($text, $unit);
        } catch (\InvalidArgumentException) {
            $milli = -1;
        }
        if ($milli < 0) {
            throw ValidationException::withMessages([$field => __('pos.stock.quantity_invalid')]);
        }

        return $milli;
    }
}
