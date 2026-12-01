<?php

namespace App\Services\Billing;

use App\Exceptions\PosConflict;
use App\Models\Agent;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\CarryOver;
use App\Models\DayClose;
use App\Models\DayCloseAddendum;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Shift;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Pricing\PromotionReport;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Business-day report and close (POS_REBUILD_PLAN.md §5 step 8). All amounts are integer RWF.
 *
 * Two views of the same day, each from authoritative rows (formulas in docs/BILLING.md):
 * - SALES of the day's orders (orders.business_date = D):
 *     gross = Σ sent units × snapshotted price;  voided = Σ voids on those lines;
 *     discounts and service charge = Σ over the active (open/paid) bill of each bill number;
 *     net sales = gross − voided − discounts + service charge  (= billed + not yet billed).
 *     paid toward them = Σ net paid of those bills (all versions);  outstanding = billed − paid + not billed.
 * - MONEY moved during the day (business_date = D on payments and reversals):
 *     received per method (amount, tips), reversed per method, net = received − reversed.
 *   Superseded bill versions never count as sales, so a bill with three versions is counted once;
 *   a partly reversed payment counts its amount once as received and its reversal once as reversed.
 */
final class DayCloseService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly ShiftService $shifts,
        private readonly AuditLogger $audit,
        private readonly PromotionReport $promotions,
    ) {}

    /** The day to close: the oldest business day with activity that is not closed yet. */
    public function nextDayToClose(): string
    {
        $lastClosed = DayClose::query()->max('business_date');
        $candidates = array_filter([
            Order::query()->when($lastClosed, fn ($q) => $q->where('business_date', '>', $lastClosed))->min('business_date'),
            Payment::query()->whereNotNull('business_date')->when($lastClosed, fn ($q) => $q->where('business_date', '>', $lastClosed))->min('business_date'),
        ]);

        return $candidates === [] ? BusinessDay::today() : (string) min(array_map(fn ($d) => CarbonImmutable::parse($d)->toDateString(), $candidates));
    }

    /** @return array<string, mixed> */
    public function report(string $date): array
    {
        $orders = Order::query()->where('business_date', $date)->with(['table:id,name', 'waiter:id,name'])->get();
        $orderIds = $orders->modelKeys();

        // ── Sales of the day's orders ──
        $sent = OrderItem::query()->whereIn('order_id', $orderIds)->where('status', 'sent')->get();
        $gross = (int) $sent->sum(fn (OrderItem $l) => $l->qty * $l->unit_price);
        $voids = OrderItemVoid::query()->whereIn('order_id', $orderIds)->get();
        $voided = (int) $voids->sum('amount');
        $active = Bill::query()->whereIn('order_id', $orderIds)->whereIn('status', ['open', 'paid'])->get();
        $discounts = (int) $active->sum('discount');
        $serviceCharge = (int) $active->sum('service_charge');
        $billed = (int) $active->sum('total');
        $billedItems = (int) $active->sum('subtotal');
        $notBilled = ($gross - $voided) - $billedItems;
        $netSales = $gross - $voided - $discounts + $serviceCharge;
        $paidToward = (int) $active->sum(fn (Bill $b) => $b->netPaid());

        // ── Money moved during the day ──
        $payments = Payment::query()->where('business_date', $date)->where('status', 'confirmed')->get();
        $reversals = PaymentReversal::query()->where('business_date', $date)->get();
        $byMethod = collect(Payment::METHODS)->mapWithKeys(fn ($m) => [$m => [
            'received' => (int) $payments->where('method', $m)->sum('amount'),
            'tips' => (int) $payments->where('method', $m)->sum('tip'),
            'count' => $payments->where('method', $m)->count(),
            'reversed' => (int) $reversals->where('method', $m)->sum('amount'),
            'net' => (int) $payments->where('method', $m)->sum('amount') - (int) $reversals->where('method', $m)->sum('amount'),
        ]])->all();
        $received = (int) $payments->sum('amount');
        $reversed = (int) $reversals->sum('amount');

        // ── Cash drawers ──
        $shiftIds = $payments->pluck('shift_id')->merge($reversals->pluck('shift_id'))->filter()->unique()->values();
        $shifts = Shift::query()->whereIn('id', $shiftIds)->with('user:id,name')->orderBy('id')->get()->map(fn (Shift $s) => [
            'id' => $s->id, 'user' => $s->user->name, 'status' => $s->status,
            'opening_float' => $s->opening_float,
            'expected_cash' => $s->status === 'open' ? $this->shifts->expectedCash($s) : $s->expected_cash,
            'counted_cash' => $s->counted_cash, 'variance' => $s->variance, 'note' => $s->note,
        ]);

        // ── What still needs doing ──
        $carried = CarryOver::query()->where('from_date', $date)->pluck('order_id')->all();
        $unresolved = Order::query()->where('business_date', '<=', $date)->whereIn('status', Order::UNRESOLVED_STATUSES)
            ->with(['table:id,name', 'waiter:id,name'])->orderBy('business_date')->orderBy('number')->get()
            ->map(fn (Order $o) => $this->presentUnresolved($o, in_array($o->id, $carried, true)));
        $pending = Payment::query()->reserving()
            ->whereHas('order', fn ($q) => $q->where('business_date', '<=', $date))->count();
        $earlierOpenDay = $this->earlierUnclosedDay($date);

        $checks = $this->reconcile($active, $sent, $gross, $voided, $billedItems, $discounts, $serviceCharge, $netSales, $billed, $notBilled);

        $blockers = [];
        if ($unresolved->contains(fn ($o) => ! $o['carried_over'])) {
            $blockers[] = 'unresolved_orders';
        }
        if ($pending > 0) {
            $blockers[] = 'pending_payments';
        }
        if ($shifts->contains(fn ($s) => $s['status'] === 'open')) {
            $blockers[] = 'open_shifts';
        }
        if ($earlierOpenDay !== null) {
            $blockers[] = 'earlier_day_open';
        }
        // Phase 7: what was done during an internet outage must be in the figures before they are frozen.
        if (Agent::query()->whereNull('revoked_at')->where('offline_pending', '>', 0)->exists()) {
            $blockers[] = 'offline_unsynced';
        }
        if (SyncOperation::query()->where('status', 'conflict')->where('business_date', '<=', $date)->exists()) {
            $blockers[] = 'sync_conflicts';
        }
        if (! $checks['ok']) {
            $blockers[] = 'reconciliation';
        }

        [$start, $end] = BusinessDay::window($date);

        return [
            'business_date' => $date,
            'window' => ['from' => $start->toIso8601String(), 'to' => $end->toIso8601String(), 'timezone' => BusinessDay::TIMEZONE],
            'closed' => DayClose::where('business_date', $date)->exists(),
            'sales' => [
                'orders' => $orders->count(),
                'gross' => $gross, 'voided' => $voided, 'discounts' => $discounts, 'service_charge' => $serviceCharge,
                'net' => $netSales, 'billed' => $billed, 'not_billed' => $notBilled,
                'paid' => $paidToward, 'outstanding' => $billed - $paidToward + $notBilled,
            ],
            'money' => [
                'by_method' => $byMethod, 'received' => $received, 'tips' => (int) $payments->sum('tip'),
                'reversed' => $reversed, 'net' => $received - $reversed,
                // Still owed to customers: not sent yet, requested from the provider (not refunded until it
                // confirms), or refused by it. Only "refunded" and cash handed back are settled.
                'refunds_due' => (int) $reversals->whereIn('refund_status', PaymentReversal::REFUND_OPEN)->sum('amount'),
                'refunds_requested' => (int) $reversals->where('refund_status', 'refund_requested')->sum('amount'),
            ],
            'cash' => [
                'shifts' => $shifts->values(),
                'received' => $byMethod['cash']['received'], 'tips' => $byMethod['cash']['tips'], 'returned' => $byMethod['cash']['reversed'],
                'expected' => (int) $shifts->sum('expected_cash'),
                'counted' => (int) $shifts->sum('counted_cash'),
                'variance' => (int) $shifts->sum('variance'),
            ],
            'voids' => [
                'return_to_stock' => (int) $voids->where('disposition', 'return_to_stock')->sum('amount'),
                'waste' => (int) $voids->where('disposition', 'waste')->sum('amount'),
                'count' => $voids->count(),
            ],
            'corrections_today' => [
                'voids' => (int) OrderItemVoid::query()->where('business_date', $date)->whereNotIn('order_id', $orderIds)->sum('amount'),
                'reversals_on_earlier_orders' => (int) $reversals->whereNotIn('order_id', $orderIds)->sum('amount'),
                'payments_on_earlier_orders' => (int) $payments->whereNotIn('order_id', $orderIds)->sum('amount'),
            ],
            // Cost of promotions to the venue (absorbed discounts). Not income, not a receivable.
            'promotions' => $this->promotions->between($date, $date),
            'unresolved' => $unresolved->values(),
            'pending_payments' => $pending,
            'earlier_open_day' => $earlierOpenDay,
            'reconciliation' => $checks,
            'blockers' => $blockers,
            'can_close' => $blockers === [],
        ];
    }

    /**
     * Independent checks that the numbers agree. A failure blocks the close: it means a bug or a
     * tampered row, never something to paper over.
     */
    private function reconcile(Collection $active, Collection $sent, int $gross, int $voided, int $billedItems, int $discounts, int $serviceCharge, int $netSales, int $billed, int $notBilled): array
    {
        $problems = [];

        // Each active bill: its lines add up to its subtotal, and its total = subtotal − discount + service charge.
        $lineSums = BillLine::query()->whereIn('bill_id', $active->modelKeys())->selectRaw('bill_id, SUM(line_total) AS s, SUM(qty * unit_price) AS q')->groupBy('bill_id')->get()->keyBy('bill_id');
        foreach ($active as $bill) {
            $sum = $lineSums->get($bill->id);
            if ((int) ($sum->s ?? 0) !== $bill->subtotal || (int) ($sum->q ?? 0) !== $bill->subtotal
                || $bill->total !== $bill->subtotal - $bill->discount + $bill->service_charge) {
                $problems[] = "bill {$bill->label()} does not add up";
            }
            $net = $bill->netPaid();
            if ($bill->status === 'paid' && $net !== $bill->total) {
                $problems[] = "paid bill {$bill->label()} has {$net} paid for a total of {$bill->total}";
            }
        }
        // Sales identity: what was sold = what is billed + what is not billed yet.
        if ($netSales !== $billed + $notBilled) {
            $problems[] = "net sales {$netSales} ≠ billed {$billed} + not billed {$notBilled}";
        }
        if ($notBilled < 0) {
            $problems[] = 'more is billed than was sold';
        }
        // No payment reversed beyond its amount, and every reversal counted on its bill.
        $overReversed = Payment::query()->whereColumn('reversed_total', '>', 'amount')->count();
        $reversalMismatch = DB::table('payments')->selectRaw('payments.id')
            ->leftJoinSub(DB::table('payment_reversals')->selectRaw('payment_id, SUM(amount) AS s')->groupBy('payment_id'), 'r', 'r.payment_id', '=', 'payments.id')
            ->whereRaw('payments.reversed_total <> COALESCE(r.s, 0)')->count();
        if ($overReversed + $reversalMismatch > 0) {
            $problems[] = 'payment reversal totals do not match their reversal records';
        }
        // Voided units on every line match the void records.
        $voidMismatch = DB::table('order_items')->selectRaw('order_items.id')
            ->leftJoinSub(DB::table('order_item_voids')->selectRaw('order_item_id, SUM(qty) AS s')->groupBy('order_item_id'), 'v', 'v.order_item_id', '=', 'order_items.id')
            ->whereRaw('order_items.voided_qty <> COALESCE(v.s, 0)')->count();
        if ($voidMismatch > 0) {
            $problems[] = 'voided quantities do not match their void records';
        }

        // Every sent line still matches the price snapshot it was charged at (phase 6).
        $badSnapshots = $sent->filter(fn (OrderItem $l) => ! $this->pricingConsistent($l))->count();
        if ($badSnapshots > 0) {
            $problems[] = "{$badSnapshots} order line(s) do not match their price snapshot";
        }

        return ['ok' => $problems === [], 'problems' => $problems];
    }

    /** @param list<int> $orderIds */
    /**
     * A rule-priced line charges what its frozen snapshot says (unless the price was set by hand). sponsor_share
     * is not money: lines priced before phase 4b may carry a legacy value, which the documented correction lists.
     */
    private function pricingConsistent(OrderItem $line): bool
    {
        if ($line->price_rule_id === null) {
            return $line->sponsor_id === null;
        }
        $snap = $line->pricing ?? [];
        if (($snap['rule_id'] ?? null) !== $line->price_rule_id || ($snap['base_price'] ?? null) !== $line->base_price) {
            return false;
        }

        return $line->price_overridden_by !== null || ($snap['unit_price'] ?? null) === $line->unit_price;
    }

    public function carryOver(User $actor, string $date, array $orderIds, string $reason): Collection
    {
        if (! $actor->is_owner) {
            throw PosConflict::because('owner_only');
        }

        return DB::transaction(function () use ($actor, $date, $orderIds, $reason) {
            if (DayClose::where('business_date', $date)->exists()) {
                throw PosConflict::because('day_closed');
            }
            $orders = Order::query()->whereKey($orderIds)->lockForUpdate()->get();
            $created = collect();
            foreach ($orders as $order) {
                if (! in_array($order->status, ['open', 'billed'], true) || $order->business_date->toDateString() > $date) {
                    throw PosConflict::because('carry_over_not_allowed', ['number' => $order->number]);
                }
                if (! $order->lines()->where('status', 'sent')->exists()) {
                    throw PosConflict::because('carry_over_not_allowed', ['number' => $order->number]); // nothing served: cancel it instead
                }
                $outstanding = $this->outstanding($order);
                try {
                    $carry = CarryOver::create([
                        'order_id' => $order->id, 'from_date' => $date, 'reason' => $reason, 'outstanding' => $outstanding,
                        'approved_by' => $actor->id, 'created_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    continue; // already carried over from this day
                }
                $this->audit->record('order.carried_over', $order, after: ['from_date' => $date, 'outstanding' => $outstanding], context: ['reason' => $reason]);
                $created->push($carry);
            }

            return $created;
        });
    }

    public function close(User $actor, string $date, ?string $note, string $uuid): DayClose
    {
        if ($existing = DayClose::where('client_uuid', $uuid)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($actor, $date, $note, $uuid) {
                // One close at a time, venue-wide.
                DB::table('settings')->lockForUpdate()->first();
                if (DayClose::where('business_date', $date)->exists()) {
                    throw PosConflict::because('day_closed');
                }
                if ($date > BusinessDay::today()) {
                    throw PosConflict::because('day_in_future');
                }

                $report = $this->report($date);
                if (! $report['can_close']) {
                    throw PosConflict::because('day_cannot_close', ['blockers' => implode(', ', $report['blockers'])]);
                }

                $close = DayClose::create([
                    'business_date' => $date, 'snapshot' => $report, 'cash_variance' => $report['cash']['variance'],
                    'closed_by' => $actor->id, 'note' => $note ? trim($note) : null, 'client_uuid' => $uuid, 'closed_at' => now(),
                ]);
                $this->audit->record('day.closed', $close, after: [
                    'business_date' => $date, 'net_sales' => $report['sales']['net'], 'money_net' => $report['money']['net'],
                    'cash_variance' => $report['cash']['variance'], 'carried_over' => collect($report['unresolved'])->where('carried_over', true)->count(),
                ], context: ['note' => $note]);

                return $close;
            });
        } catch (UniqueConstraintViolationException) {
            throw PosConflict::because('day_closed');
        }
    }

    public function addNote(User $actor, DayClose $close, string $note): DayCloseAddendum
    {
        $addendum = DayCloseAddendum::create(['day_close_id' => $close->id, 'note' => trim($note), 'created_by' => $actor->id, 'created_at' => now()]);
        $this->audit->record('day.note_added', $close, after: ['note' => $addendum->note]);

        return $addendum;
    }

    private function outstanding(Order $order): int
    {
        $sent = $order->lines()->where('status', 'sent')->get();
        $active = Bill::query()->where('order_id', $order->id)->whereIn('status', ['open', 'paid'])->get();
        $notBilled = array_sum(array_map(fn ($l) => $l['qty'] * $l['unit_price'], $this->billing->unbilled($sent, $active)));

        return (int) $active->sum(fn (Bill $b) => $b->balance()) + $notBilled;
    }

    /** @return array<string, mixed> */
    private function presentUnresolved(Order $order, bool $carried): array
    {
        return [
            'id' => $order->id, 'number' => $order->number, 'business_date' => $order->business_date->toDateString(),
            'status' => $order->status, 'table' => $order->table->name, 'waiter' => $order->waiter->name,
            'outstanding' => $this->outstanding($order), 'carried_over' => $carried,
            'has_sent_items' => $order->lines()->where('status', 'sent')->exists(),
        ];
    }

    private function earlierUnclosedDay(string $date): ?string
    {
        $lastClosed = DayClose::query()->where('business_date', '<', $date)->max('business_date');
        $earliest = Order::query()->where('business_date', '<', $date)
            ->when($lastClosed, fn ($q) => $q->where('business_date', '>', $lastClosed))->min('business_date');

        return $earliest ? CarbonImmutable::parse($earliest)->toDateString() : null;
    }
}
