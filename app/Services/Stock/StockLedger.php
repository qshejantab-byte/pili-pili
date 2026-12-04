<?php

namespace App\Services\Stock;

use App\Exceptions\PosConflict;
use App\Models\Item;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\RecipeVersion;
use App\Models\SendBatch;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BusinessDay;
use App\Support\Qty;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The stock ledger (POS_REBUILD_PLAN.md §6, docs/STOCK.md). Every change to a stock balance goes through post():
 * one movement row and the new balance, in the caller's transaction, with the stock item row locked.
 *
 * Rules:
 * - Stock leaves when an item is SENT (never at billing, payment or printing), using the item's current recipe,
 *   or for an offline Send the recipe version the venue agent used.
 * - A void puts back exactly what that line took (from its own sale movements, not today's recipe), or records
 *   it as waste. The original sale movement is never changed.
 * - Each movement has a unique source_key, so a retried request or a replayed offline operation cannot post twice.
 * - A movement dated before a later count (only offline replays are dated in the past) is already included in that
 *   count: it is recorded with no effect on the balance and points at the count (counted_in_id).
 */
final class StockLedger
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Deducts what the sent lines use. Called inside OrderService::send (and when an amendment adds a served item).
     *
     * @param  Collection<int, OrderItem>  $lines
     * @param  array<string, ?int>  $recipeVersions  offline Send: line uuid => recipe version used by the agent (null = none)
     */
    public function consumeSent(User $actor, Collection $lines, ?SendBatch $batch, array $recipeVersions = []): void
    {
        $current = Item::query()->whereKey($lines->pluck('item_id')->unique())->pluck('recipe_version_id', 'id');
        $postings = [];
        foreach ($lines as $line) {
            $versionId = array_key_exists((string) $line->client_uuid, $recipeVersions)
                ? $recipeVersions[$line->client_uuid]
                : ($current[$line->item_id] ?? null);
            if ($versionId === null) {
                continue; // no recipe: nothing is invented
            }
            $version = RecipeVersion::query()->with('lines')->find($versionId);
            if ($version === null || $version->item_id !== $line->item_id) {
                throw ValidationException::withMessages(['recipe' => __('pos.stock.unknown_recipe')]);
            }
            foreach ($version->lines as $ingredient) {
                $postings[] = [$ingredient->stock_item_id, -Qty::fromDb($ingredient->quantity) * $line->qty, $line, $version->id];
            }
        }

        $items = $this->lock(array_column($postings, 0));
        foreach ($postings as [$stockItemId, $quantity, $line, $versionId]) {
            $this->post($items[$stockItemId], 'sale', $quantity, [
                'order_id' => $line->order_id, 'order_item_id' => $line->id, 'send_batch_id' => $batch?->id,
                'recipe_version_id' => $versionId, 'user_id' => $actor->id,
                'reason' => "{$line->qty} × {$line->item_name}",
                'source_key' => "sale:{$line->id}:{$stockItemId}",
            ]);
        }
    }

    /** A void of sent units: back to stock, or recorded as waste. Uses what the line really took when it was sent. */
    public function voided(OrderItemVoid $void, OrderItem $line): void
    {
        $sales = StockMovement::query()->where('order_item_id', $line->id)->where('type', 'sale')->orderBy('stock_item_id')->get();
        $items = $this->lock($sales->pluck('stock_item_id')->all());
        $wasted = $void->disposition === 'waste';

        foreach ($sales as $sale) {
            $taken = -Qty::fromDb($sale->quantity);
            $amount = intdiv($taken, $line->qty) * $void->qty; // exact: the sale was per-unit × qty
            $already = StockMovement::query()->where('order_item_id', $line->id)->where('stock_item_id', $sale->stock_item_id)
                ->whereNotNull('order_item_void_id')->get()->sum(fn (StockMovement $m) => abs(Qty::fromDb($m->quantity)));
            if ($already + $amount > $taken) {
                throw new \LogicException('A void cannot give back more than the line took.'); // rolls the void back
            }

            $this->post($items[$sale->stock_item_id], $wasted ? 'waste' : 'void_return', $wasted ? -$amount : $amount, [
                'order_id' => $line->order_id, 'order_item_id' => $line->id, 'send_batch_id' => $sale->send_batch_id,
                'order_item_void_id' => $void->id, 'recipe_version_id' => $sale->recipe_version_id, 'user_id' => $void->voided_by,
                'business_date' => $void->business_date, 'reason' => trim("{$void->qty} × {$void->item_name}: {$void->reason} {$void->note}"),
                'source_key' => "void:{$void->id}:{$sale->stock_item_id}",
            ], change: $wasted ? 0 : null); // waste: the stock already left when the item was sent
        }
    }

    /**
     * Receive, adjust, waste, count or opening balance, entered by a person.
     *
     * @param  array{type: string, quantity: string, unit: string, reason?: ?string, reference?: ?string, client_uuid: string, seen_balance?: ?string}  $data
     */
    public function record(User $actor, StockItem $item, array $data): StockMovement
    {
        $key = "manual:{$data['client_uuid']}";
        if ($existing = StockMovement::where('source_key', $key)->first()) {
            if ($existing->stock_item_id !== $item->id) {
                throw PosConflict::because('duplicate_request');
            }

            return $existing; // the same request again (double tap, lost answer)
        }
        $entered = Qty::parse($data['quantity'], $data['unit']);
        $type = $data['type'];

        return DB::transaction(function () use ($actor, $item, $data, $entered, $type, $key) {
            $item = $this->lock([$item->id])[$item->id];
            $before = $item->balanceMilli();
            if (isset($data['seen_balance']) && Qty::fromDb($data['seen_balance']) !== $before) {
                throw PosConflict::because('stock_changed'); // something was sent or received while counting
            }
            if ($type === 'opening' && $item->counted_at !== null) {
                throw PosConflict::because('stock_already_counted'); // later corrections are counts
            }
            $valid = match ($type) {
                'receive', 'waste' => $entered > 0,
                'adjust' => $entered !== 0,
                'count', 'opening' => $entered >= 0,
            };
            if (! $valid) {
                throw ValidationException::withMessages(['quantity' => __('pos.stock.quantity_invalid')]);
            }
            $quantity = match ($type) {
                'receive' => $entered,
                'waste' => -$entered,
                'adjust' => $entered,
                'count', 'opening' => $entered - $before, // the counted quantity becomes the balance
            };

            $movement = $this->post($item, $type, $quantity, [
                'user_id' => $actor->id, 'entered' => "{$data['quantity']} {$data['unit']}",
                'reason' => $data['reason'] ?? null, 'reference' => $data['reference'] ?? null, 'source_key' => $key,
            ]);
            $this->audit->record("stock.{$type}", $item, ['balance' => Qty::format($before, $item->unit)], [
                'balance' => Qty::format(Qty::fromDb($movement->balance_after), $item->unit),
                'quantity' => Qty::format($quantity, $item->unit), 'entered' => $movement->entered,
            ], ['movement_id' => $movement->id, 'reason' => $movement->reason, 'reference' => $movement->reference]);

            return $movement;
        });
    }

    /**
     * The reconciliation check: stock items whose balance is not the sum of their movements' balance changes, or
     * whose movements do not chain (each one starting where the previous one ended). Empty = the ledger is sound.
     *
     * @return list<array{id: int, name: string, balance: string, ledger: string}>
     */
    public static function mismatches(): array
    {
        $totals = StockMovement::query()->selectRaw('stock_item_id, SUM(balance_change) AS total')->groupBy('stock_item_id')->pluck('total', 'stock_item_id');
        $broken = StockMovement::query()->from('stock_movements as m')
            ->join('stock_movements as prev', fn ($j) => $j->on('prev.stock_item_id', '=', 'm.stock_item_id')
                ->whereRaw('prev.id = (SELECT MAX(p.id) FROM stock_movements p WHERE p.stock_item_id = m.stock_item_id AND p.id < m.id)'))
            ->whereColumn('prev.balance_after', '!=', 'm.balance_before')->distinct()->pluck('m.stock_item_id')->all();

        return StockItem::query()->orderBy('id')->get()
            ->filter(fn (StockItem $s) => $s->balanceMilli() !== Qty::fromDb($totals[$s->id] ?? '0') || in_array($s->id, $broken, true))
            ->map(fn (StockItem $s) => ['id' => $s->id, 'name' => $s->name, 'balance' => $s->balance, 'ledger' => (string) ($totals[$s->id] ?? '0')])
            ->values()->all();
    }

    /**
     * Locks the stock items (always in id order, so two sends touching the same items cannot deadlock).
     *
     * @param  list<int>  $ids
     * @return array<int, StockItem>
     */
    private function lock(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids === [] ? [] : StockItem::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
    }

    /** Writes one movement and the new balance. $change defaults to $quantity. */
    private function post(StockItem $item, string $type, int $quantity, array $attributes, ?int $change = null): StockMovement
    {
        $change ??= $quantity;
        $at = now();
        $countedIn = null;
        if ($change !== 0 && ! in_array($type, ['count', 'opening'], true)) {
            $countedIn = StockMovement::query()->where('stock_item_id', $item->id)->whereIn('type', ['count', 'opening'])
                ->where('occurred_at', '>', $at)->orderBy('occurred_at')->value('id');
            if ($countedIn !== null) {
                $change = 0; // a later count already saw this (an offline movement arriving after the count)
            }
        }

        $before = $item->balanceMilli();
        $movement = StockMovement::create([
            ...$attributes,
            'stock_item_id' => $item->id, 'type' => $type, 'quantity' => Qty::toDb($quantity), 'balance_change' => Qty::toDb($change),
            'balance_before' => Qty::toDb($before), 'balance_after' => Qty::toDb($before + $change), 'counted_in_id' => $countedIn,
            'business_date' => $attributes['business_date'] ?? BusinessDay::today(), 'occurred_at' => $at,
        ]);
        $item->balance = Qty::toDb($before + $change);
        if (in_array($type, ['count', 'opening'], true) && $item->counted_at === null) {
            $item->counted_at = $at;
        }
        $item->save();

        return $movement;
    }
}
