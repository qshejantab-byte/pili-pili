<?php

namespace App\Services\Orders;

use App\Exceptions\PosConflict;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\SendBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Review of voids (owner decision, 2026-12-09; permission voids.approve).
 *
 * A void takes effect at once (CANCEL ticket, bill, stock). Afterwards a second person approves or rejects it:
 * - nobody reviews their own void (the Owner's own voids were approved automatically when made);
 * - a void is reviewed once; the void record itself never changes, only its review fields;
 * - approve: nothing else changes;
 * - reject while the order is still open or billed: the item goes back on the order as a new sent line at the
 *   same price, under a "send" with no kitchen ticket (the kitchen already made it). It must be billed and paid.
 *   If the goods had gone back to stock, the stock is taken again. A billed order reopens, like any added item;
 * - reject when the order is already paid or closed: nothing can be charged any more. The rejection is
 *   recorded against the person who voided, with the amount, as "not recovered".
 */
final class VoidReview
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly StockLedger $stock,
    ) {}

    public function approve(User $actor, OrderItemVoid $void, ?string $note): OrderItemVoid
    {
        return DB::transaction(function () use ($actor, $void, $note) {
            $void = $this->lockPending($actor, $void);
            $void->forceFill(['review_status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $this->clean($note)])->save();
            $this->audit->record('void.approved', $void, ['review_status' => 'pending'], ['review_status' => 'approved', 'note' => $void->review_note],
                ['order_id' => $void->order_id, 'voided_by' => $void->voided_by, 'amount' => $void->amount]);

            return $void;
        });
    }

    public function reject(User $actor, OrderItemVoid $void, string $reason): OrderItemVoid
    {
        $reason = $this->clean($reason);
        if ($reason === null || mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => __('pos.void_review.reason_required')]);
        }

        return DB::transaction(function () use ($actor, $void, $reason) {
            $void = $this->lockPending($actor, $void);
            $order = Order::query()->lockForUpdate()->findOrFail($void->order_id);
            if ($order->status === 'amending') {
                throw PosConflict::because('order_being_amended');
            }

            $line = null;
            if (in_array($order->status, ['open', 'billed'], true)) {
                $line = $this->putBack($actor, $order, $void, $reason);
            }
            $void->forceFill([
                'review_status' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
                'review_note' => $reason, 'reinstated_item_id' => $line?->id,
            ])->save();
            $this->audit->record('void.rejected', $void, ['review_status' => 'pending'], [
                'review_status' => 'rejected', 'reason' => $reason, 'reinstated_item_id' => $line?->id, 'recovered' => $line !== null,
            ], ['order_id' => $order->id, 'order_status' => $order->status, 'voided_by' => $void->voided_by, 'amount' => $void->amount]);

            return $void;
        });
    }

    /** True when a rejection would put the item back on the order (it is still open or billed). */
    public static function recoverable(Order $order): bool
    {
        return in_array($order->status, ['open', 'billed'], true);
    }

    private function lockPending(User $actor, OrderItemVoid $void): OrderItemVoid
    {
        $void = OrderItemVoid::query()->lockForUpdate()->findOrFail($void->id);
        if ($void->review_status !== 'pending') {
            throw PosConflict::because('void_already_reviewed');
        }
        if ($void->voided_by === $actor->id) {
            throw PosConflict::because('void_own');
        }

        return $void;
    }

    /** The voided units come back as a new sent line, billed like any other item. No ticket prints. */
    private function putBack(User $actor, Order $order, OrderItemVoid $void, string $reason): OrderItem
    {
        $original = OrderItem::query()->findOrFail($void->order_item_id);
        if ($order->status === 'billed') {
            $order->forceFill(['status' => 'open'])->save();
            DiningTable::whereKey($order->dining_table_id)->update(['status' => 'occupied']);
            $this->audit->record('order.reopened', $order, ['status' => 'billed'], ['status' => 'open'], ['reason' => 'void rejected']);
        }

        $batch = SendBatch::create([
            'order_id' => $order->id, 'user_id' => $actor->id, 'client_uuid' => (string) Str::uuid(),
            'note' => Str::limit(__('pos.void_review.batch_note', ['reason' => $reason]), 255, ''), 'sent_at' => now(),
        ]);
        $line = OrderItem::create([
            'order_id' => $order->id, 'item_id' => $original->item_id, 'department_id' => $original->department_id,
            'item_name' => $original->item_name, 'qty' => $void->qty, 'voided_qty' => 0, 'note' => null,
            'base_price' => $original->base_price, 'unit_price' => $void->unit_price,
            'price_overridden_by' => $original->price_overridden_by, 'price_rule_id' => $original->price_rule_id,
            'sponsor_id' => $original->sponsor_id, 'sponsor_share' => $original->sponsor_share, 'pricing' => $original->pricing,
            'status' => 'sent', 'send_batch_id' => $batch->id, 'added_by' => $actor->id, 'client_uuid' => (string) Str::uuid(),
        ]);

        // The goods had gone back to the shelf: they leave it again, with the recipe the original line used.
        if ($void->disposition === 'return_to_stock') {
            $version = StockMovement::query()->where('order_item_id', $original->id)->where('type', 'sale')->value('recipe_version_id');
            if ($version !== null) {
                $this->stock->consumeSent($actor, collect([$line]), $batch, [$line->client_uuid => $version]);
            }
        }

        return $line;
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, 255);
    }
}
