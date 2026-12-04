<?php

namespace App\Services\Billing;

use App\Exceptions\PosConflict;
use App\Models\Bill;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\AccessGuard;
use App\Services\AuditLogger;
use App\Services\Orders\PriceResolver;
use App\Services\Orders\VoidService;
use App\Services\Stock\StockLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Amending a paid bill (POS_REBUILD_PLAN.md §5 step 7; orders.amend_paid).
 *
 * 1. start: the paid bill is replaced by a new open version (same number); it is credited with everything
 *    already paid (payments stay where they are). The order becomes "amending": it does not take the table
 *    back (another party may sit there now) but it blocks day close.
 * 2. corrections: void units (with reason and stock choice) and/or add items. Each change is a new version.
 * 3. the difference: collect it with a normal payment, or reverse part of the earlier payments (refund).
 * 4. finish: only when the new total equals what is paid. The new version is marked paid, a new receipt
 *    (marked AMENDED) prints, the order is paid again. The original bill, its payments and its receipt
 *    stay exactly as they were.
 */
final class AmendmentService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly VoidService $voids,
        private readonly PriceResolver $prices,
        private readonly AccessGuard $guard,
        private readonly AuditLogger $audit,
        private readonly StockLedger $stock,
    ) {}

    /** @return array{0: OrderAmendment, 1: Bill} */
    public function start(User $actor, Bill $bill, string $reason, string $uuid): array
    {
        if ($existing = OrderAmendment::where('client_uuid', $uuid)->first()) {
            if ($existing->original_bill_id !== $bill->id) {
                throw PosConflict::because('duplicate_request');
            }

            return [$existing, $this->currentBill($existing)];
        }

        try {
            return DB::transaction(function () use ($actor, $bill, $reason, $uuid) {
                $order = Order::query()->lockForUpdate()->findOrFail($bill->order_id);
                $bill = Bill::query()->lockForUpdate()->findOrFail($bill->id);
                if ($order->status !== 'paid' || $bill->status !== 'paid') {
                    throw PosConflict::because('amend_only_paid');
                }
                if (Bill::where('number', $bill->number)->where('version', '>', $bill->version)->exists()) {
                    throw PosConflict::because('bill_superseded');
                }

                $amendment = OrderAmendment::create([
                    'order_id' => $order->id, 'original_bill_id' => $bill->id, 'status' => 'open', 'reason' => $reason,
                    'original_total' => $bill->total, 'started_by' => $actor->id, 'client_uuid' => $uuid, 'started_at' => now(),
                ]);
                $bill->setRelation('order', $order);
                $new = $this->billing->reissue($actor, $bill, $this->billing->linesOf($bill), ['origin' => 'amendment'], 'bill.amendment_started', [
                    'amendment_id' => $amendment->id, 'reason' => $reason,
                ]);
                $order->forceFill(['status' => 'amending'])->save();
                $this->audit->record('order.amendment_started', $order, ['status' => 'paid'], ['status' => 'amending'], [
                    'amendment_id' => $amendment->id, 'bill' => $bill->label(), 'reason' => $reason,
                ]);

                return [$amendment, $new];
            });
        } catch (UniqueConstraintViolationException) {
            throw PosConflict::because('amendment_open');
        }
    }

    /** Removes units from the amended bill (a void of sent units, with reason and stock choice). */
    public function removeUnits(User $actor, OrderAmendment $amendment, OrderItem $line, array $data): Bill
    {
        $this->assertOpen($amendment);
        $current = $this->currentBill($amendment);
        if (! $current->lines()->where('order_item_id', $line->id)->exists()) {
            throw ValidationException::withMessages(['order_item_id' => __('pos.amendments.not_on_bill')]);
        }
        $this->voids->voidSent($actor, Order::findOrFail($amendment->order_id), $line, $data, $amendment);

        return $this->currentBill($amendment);
    }

    /**
     * Adds an item that was served but not billed (or a corrected price, with pricing.override).
     *
     * @param  array{item_id: int, qty: int, unit_price?: ?int, note?: ?string, client_uuid: string}  $data
     */
    public function addItem(User $actor, OrderAmendment $amendment, array $data): Bill
    {
        $this->assertOpen($amendment);
        if (OrderItem::where('client_uuid', $data['client_uuid'])->exists()) {
            return $this->currentBill($amendment);
        }
        $item = Item::find($data['item_id']) ?? throw ValidationException::withMessages(['item_id' => __('pos.orders.item_unavailable')]);
        $price = $this->prices->resolve($item, now());
        if (isset($data['unit_price']) && $data['unit_price'] !== $price->unitPrice) {
            $this->guard->assertPermission($actor, 'pricing.override');
        }

        return DB::transaction(function () use ($actor, $amendment, $data, $item, $price) {
            $order = Order::query()->lockForUpdate()->findOrFail($amendment->order_id);
            $amendment = OrderAmendment::query()->lockForUpdate()->findOrFail($amendment->id);
            $this->assertOpen($amendment);
            $current = $this->lockCurrentBill($amendment);

            $manual = isset($data['unit_price']) && $data['unit_price'] !== $price->unitPrice ? $data['unit_price'] : null;
            $unitPrice = $manual ?? $price->unitPrice;
            $line = OrderItem::create([
                'order_id' => $order->id, 'item_id' => $item->id, 'department_id' => $item->department_id, 'item_name' => $item->name,
                'qty' => $data['qty'], 'note' => $data['note'] ?? null, ...$price->lineAttributes($manual),
                'price_overridden_by' => $manual !== null ? $actor->id : null,
                'status' => 'sent', 'amendment_id' => $amendment->id, 'added_by' => $actor->id, 'client_uuid' => $data['client_uuid'],
            ]);
            $this->stock->consumeSent($actor, collect([$line]), null); // it was served, so its stock left (phase 8)
            $lines = [...$this->billing->linesOf($current), [
                'order_item_id' => $line->id, 'item_name' => $line->item_name, 'note' => $line->note, 'qty' => $line->qty, 'unit_price' => $unitPrice,
            ]];
            $current->setRelation('order', $order);
            $new = $this->billing->reissue($actor, $current, $lines, [], 'bill.versioned', ['reason' => 'item added in amendment', 'amendment_id' => $amendment->id]);
            $this->audit->record('order_item.added_in_amendment', $line, after: $line->only(['item_name', 'qty', 'unit_price']), context: ['amendment_id' => $amendment->id]);

            return $new;
        });
    }

    /** Ends the amendment once the new total is exactly what has been paid. */
    public function finish(User $actor, OrderAmendment $amendment, ?int $printerId = null): Bill
    {
        return DB::transaction(function () use ($actor, $amendment, $printerId) {
            $order = Order::query()->lockForUpdate()->findOrFail($amendment->order_id);
            $amendment = OrderAmendment::query()->lockForUpdate()->findOrFail($amendment->id);
            $this->assertOpen($amendment);
            $bill = $this->lockCurrentBill($amendment);

            if ($this->billing->hasPendingPayments($bill)) {
                throw PosConflict::because('bill_has_pending');
            }
            $paid = $bill->netPaid();
            if ($paid !== $bill->total) {
                throw PosConflict::because($paid < $bill->total ? 'amendment_to_collect' : 'amendment_to_refund', [
                    'amount' => abs($bill->total - $paid),
                ]);
            }

            $this->billing->markPaid($actor, $bill, $printerId, ['amendment_id' => $amendment->id]);
            $order->forceFill(['status' => 'paid', 'closed_at' => now()])->save();
            $amendment->forceFill([
                'status' => 'completed', 'final_bill_id' => $bill->id, 'final_total' => $bill->total,
                'completed_by' => $actor->id, 'completed_at' => now(),
            ])->save();
            $this->audit->record('order.amendment_completed', $order, ['status' => 'amending', 'total' => $amendment->original_total], [
                'status' => 'paid', 'total' => $bill->total, 'difference' => $bill->total - $amendment->original_total,
            ], ['amendment_id' => $amendment->id, 'bill' => $bill->label()]);

            return $bill;
        });
    }

    public function currentBill(OrderAmendment $amendment): Bill
    {
        $original = Bill::findOrFail($amendment->original_bill_id);

        return Bill::query()->where('number', $original->number)->orderByDesc('version')->firstOrFail();
    }

    private function lockCurrentBill(OrderAmendment $amendment): Bill
    {
        $original = Bill::findOrFail($amendment->original_bill_id);
        $bill = Bill::query()->where('number', $original->number)->orderByDesc('version')->lockForUpdate()->firstOrFail();
        if ($bill->status !== 'open') {
            throw PosConflict::because('bill_superseded');
        }

        return $bill;
    }

    private function assertOpen(OrderAmendment $amendment): void
    {
        if ($amendment->status !== 'open') {
            throw PosConflict::because('amendment_closed');
        }
    }
}
