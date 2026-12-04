<?php

namespace App\Services\Reports;

use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use Illuminate\Support\Collection;

/**
 * SALES of the orders of one or more business days (orders.business_date between $from and $to). The single
 * source of the sales formulas, used by day close and by every report (formulas in docs/BILLING.md, docs/REPORTS.md):
 *
 *   gross       = Σ sent units × price charged (the snapshotted price, promotions included)
 *   voided      = Σ voids on those lines
 *   discounts   = Σ discount of the active (open/paid) version of each bill number; service charge the same way
 *   net sales   = gross − voided − discounts + service charge  (= billed + not yet billed)
 *   paid        = Σ net paid toward those bills (all versions);  outstanding = billed − paid + not billed
 *
 * Superseded bill versions never count, so a bill with three versions is counted once.
 */
final class SalesPeriod
{
    /**
     * @param  Collection<int, Order>  $orders
     * @param  Collection<int, OrderItem>  $sent
     * @param  Collection<int, OrderItemVoid>  $voids
     * @param  Collection<int, Bill>  $active
     */
    private function __construct(
        public readonly Collection $orders,
        public readonly Collection $sent,
        public readonly Collection $voids,
        public readonly Collection $active,
    ) {}

    public static function between(string $from, string $to): self
    {
        $orders = Order::query()->whereBetween('business_date', [$from, $to])->with(['table:id,name', 'waiter:id,name'])->get();
        $ids = $orders->modelKeys();

        return new self(
            $orders,
            OrderItem::query()->whereIn('order_id', $ids)->where('status', 'sent')->get(),
            OrderItemVoid::query()->whereIn('order_id', $ids)->get(),
            Bill::query()->whereIn('order_id', $ids)->whereIn('status', ['open', 'paid'])->get(),
        );
    }

    public function gross(): int
    {
        return (int) $this->sent->sum(fn (OrderItem $l) => $l->qty * $l->unit_price);
    }

    public function voided(): int
    {
        return (int) $this->voids->sum('amount');
    }

    /** @return array{orders: int, gross: int, voided: int, discounts: int, service_charge: int, net: int, billed: int, not_billed: int, paid: int, outstanding: int} */
    public function totals(): array
    {
        $gross = $this->gross();
        $voided = $this->voided();
        $discounts = (int) $this->active->sum('discount');
        $service = (int) $this->active->sum('service_charge');
        $billed = (int) $this->active->sum('total');
        $notBilled = ($gross - $voided) - (int) $this->active->sum('subtotal');
        $paid = (int) $this->active->sum(fn (Bill $b) => $b->netPaid());

        return [
            'orders' => $this->orders->count(),
            'gross' => $gross, 'voided' => $voided, 'discounts' => $discounts, 'service_charge' => $service,
            'net' => $gross - $voided - $discounts + $service, 'billed' => $billed, 'not_billed' => $notBilled,
            'paid' => $paid, 'outstanding' => $billed - $paid + $notBilled,
        ];
    }

    /** Net sales per business date (same formula as totals(), split by the order's day). @return array<string, int> */
    public function netByDate(): array
    {
        $dateOf = $this->orders->mapWithKeys(fn (Order $o) => [$o->id => $o->business_date->toDateString()]);
        $net = [];
        foreach ($this->sent as $l) {
            $net[$dateOf[$l->order_id]] = ($net[$dateOf[$l->order_id]] ?? 0) + $l->qty * $l->unit_price;
        }
        foreach ($this->voids as $v) {
            $net[$dateOf[$v->order_id]] = ($net[$dateOf[$v->order_id]] ?? 0) - $v->amount;
        }
        foreach ($this->active as $b) {
            $net[$dateOf[$b->order_id]] = ($net[$dateOf[$b->order_id]] ?? 0) - $b->discount + $b->service_charge;
        }
        ksort($net);

        return $net;
    }
}
