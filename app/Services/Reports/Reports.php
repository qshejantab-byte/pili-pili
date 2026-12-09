<?php

namespace App\Services\Reports;

use App\Models\Bill;
use App\Models\DayClose;
use App\Models\Department;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\ReconciliationIncident;
use App\Models\SendBatch;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use App\Services\Billing\ShiftService;
use App\Services\Pricing\PromotionReport;
use App\Support\BusinessDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The reports (Phase 9, docs/REPORTS.md). Every figure comes from SalesPeriod / MoneyPeriod (the same formulas as
 * day close), PromotionReport, or the authoritative rows themselves; nothing is recalculated a second way.
 *
 * Each report returns the same simple shape so the screen, the print-out and the CSV are generic:
 *   cards:  [{key, value, type}]                         headline figures
 *   tables: [{key, columns: [{key, type}], rows, totals}] rows are plain arrays keyed by column
 * Types: money (RWF integer), int, text, date, datetime, percent (basis points of 100 %).
 *
 * Sales by hour, item, department and staff are ITEM sales: units sent × price charged, minus voids. They add up
 * to gross − voided of the summary; bill discounts and service charge are shown on their own.
 */
final class Reports
{
    public const NAMES = ['summary', 'hours', 'items', 'departments', 'staff', 'payments', 'discounts', 'promotions', 'voids', 'refunds', 'electronic', 'print', 'shifts'];

    public function __construct(private readonly PromotionReport $promotions, private readonly ShiftService $shifts) {}

    public function build(string $name, string $from, string $to): array
    {
        return ['report' => $name, 'from' => $from, 'to' => $to, ...$this->{$name}($from, $to)];
    }

    // ── Sales ──

    private function summary(string $from, string $to): array
    {
        $period = SalesPeriod::between($from, $to);
        $sales = $period->totals();
        $money = MoneyPeriod::between($from, $to)->totals();
        $withSales = $period->sent->pluck('order_id')->unique()->count();
        $moneyByDate = Payment::query()->whereBetween('business_date', [$from, $to])->where('status', 'confirmed')
            ->selectRaw('business_date, SUM(amount) AS s')->groupBy('business_date')->pluck('s', 'business_date');
        $reversedByDate = PaymentReversal::query()->whereBetween('business_date', [$from, $to])
            ->selectRaw('business_date, SUM(amount) AS s')->groupBy('business_date')->pluck('s', 'business_date');
        $ordersByDate = $period->orders->groupBy(fn ($o) => $o->business_date->toDateString())->map->count();
        $dates = collect($period->netByDate())->keys()->merge($moneyByDate->keys())->merge($reversedByDate->keys())
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->unique()->sort()->values();
        $net = $period->netByDate();

        return [
            'cards' => [
                $this->card('net_sales', $sales['net']), $this->card('collected', $money['net']),
                $this->card('orders', $withSales, 'int'), $this->card('average_order', $withSales ? intdiv($sales['net'], $withSales) : 0),
                $this->card('outstanding', $sales['outstanding']), $this->card('refunds_due', $money['refunds_due']),
            ],
            'tables' => [
                $this->table('sales', ['line' => 'text', 'amount' => 'money'], collect([
                    ['line' => 'gross', 'amount' => $sales['gross']], ['line' => 'voided', 'amount' => -$sales['voided']],
                    ['line' => 'discounts', 'amount' => -$sales['discounts']], ['line' => 'service_charge', 'amount' => $sales['service_charge']],
                    ['line' => 'net', 'amount' => $sales['net']], ['line' => 'billed', 'amount' => $sales['billed']],
                    ['line' => 'not_billed', 'amount' => $sales['not_billed']], ['line' => 'paid', 'amount' => $sales['paid']],
                    ['line' => 'outstanding', 'amount' => $sales['outstanding']],
                ]), false, translate: ['line']),
                $this->table('by_day', ['date' => 'date', 'orders' => 'int', 'net_sales' => 'money', 'collected' => 'money'], $dates->map(fn ($d) => [
                    'date' => $d, 'orders' => (int) ($ordersByDate[$d] ?? 0), 'net_sales' => (int) ($net[$d] ?? 0),
                    'collected' => (int) ($moneyByDate[$d] ?? 0) - (int) ($reversedByDate[$d] ?? 0),
                ])),
            ],
        ];
    }

    private function hours(string $from, string $to): array
    {
        $period = SalesPeriod::between($from, $to);
        $hourOf = fn ($moment) => (int) CarbonImmutable::instance($moment)->setTimezone(BusinessDay::TIMEZONE)->format('G');
        $sentAt = SendBatch::query()->whereKey($period->sent->pluck('send_batch_id')->filter()->unique())->pluck('sent_at', 'id');
        $lineHour = $period->sent->mapWithKeys(fn (OrderItem $l) => [$l->id => $hourOf($l->send_batch_id ? $sentAt[$l->send_batch_id] : $l->created_at)]);
        $items = array_fill(0, 24, 0);
        foreach ($period->sent as $l) {
            $items[$lineHour[$l->id]] += $l->qty * $l->unit_price;
        }
        foreach ($period->voids as $v) {
            $items[$lineHour[$v->order_item_id]] -= $v->amount; // a void counts against the hour the item was sent
        }
        $collected = array_fill(0, 24, 0);
        foreach (MoneyPeriod::between($from, $to)->payments as $p) {
            $collected[$hourOf($p->confirmed_at ?? $p->created_at)] += $p->amount;
        }
        // The business day starts at day_starts_hour: list hours in that order (05:00 … 04:00).
        $start = (int) (Setting::current()?->day_starts_hour ?? 5);
        $rows = collect(range(0, 23))->map(fn ($i) => ($start + $i) % 24)
            ->filter(fn ($h) => $items[$h] !== 0 || $collected[$h] !== 0)
            ->map(fn ($h) => ['hour' => sprintf('%02d:00', $h), 'item_sales' => $items[$h], 'collected' => $collected[$h]])->values();

        return ['cards' => [], 'tables' => [$this->table('by_hour', ['hour' => 'text', 'item_sales' => 'money', 'collected' => 'money'], $rows, true)]];
    }

    private function items(string $from, string $to): array
    {
        [$rows, $total] = $this->itemLines(SalesPeriod::between($from, $to), fn (OrderItem $l) => $l->item_id.'|'.$l->item_name, fn (OrderItem $l) => [
            'item' => $l->item_name, 'department' => $this->departmentNames()[$l->department_id] ?? '—',
        ]);

        return ['cards' => [$this->card('item_sales', $total)], 'tables' => [
            $this->table('by_item', ['item' => 'text', 'department' => 'text', 'sent' => 'int', 'voided_units' => 'int', 'sold' => 'int', 'item_sales' => 'money', 'share' => 'percent'], $rows, true),
        ]];
    }

    private function departments(string $from, string $to): array
    {
        $period = SalesPeriod::between($from, $to);
        $orders = $period->sent->groupBy('department_id')->map(fn ($g) => $g->pluck('order_id')->unique()->count());
        [$rows, $total] = $this->itemLines($period, fn (OrderItem $l) => $l->department_id, fn (OrderItem $l) => [
            'department' => $this->departmentNames()[$l->department_id] ?? '—', 'orders' => (int) $orders[$l->department_id],
        ]);

        return ['cards' => [$this->card('item_sales', $total)], 'tables' => [
            $this->table('by_department', ['department' => 'text', 'orders' => 'int', 'sold' => 'int', 'item_sales' => 'money', 'share' => 'percent'], $rows, true),
        ]];
    }

    private function staff(string $from, string $to): array
    {
        $period = SalesPeriod::between($from, $to);
        $waiterOf = $period->orders->mapWithKeys(fn ($o) => [$o->id => $o->waiter_id]);
        $voidedByLine = $period->voids->groupBy('order_item_id')->map->sum('amount');
        $money = MoneyPeriod::between($from, $to);
        $tipsByOrder = $money->payments->groupBy('order_id')->map->sum('tip');
        $tipWaiter = Order::query()->whereKey($tipsByOrder->keys())->pluck('waiter_id', 'id');
        $names = User::query()->pluck('name', 'id');

        $waiters = $period->orders->groupBy('waiter_id')->map(function ($orders, $waiterId) use ($period, $waiterOf, $voidedByLine, $tipsByOrder, $tipWaiter, $names) {
            $lines = $period->sent->filter(fn ($l) => $waiterOf[$l->order_id] === $waiterId);
            $voided = (int) $lines->sum(fn ($l) => $voidedByLine[$l->id] ?? 0);
            $sales = (int) $lines->sum(fn ($l) => $l->qty * $l->unit_price) - $voided;
            $withSales = $lines->pluck('order_id')->unique()->count();

            return [
                'name' => $names[$waiterId] ?? '—', 'orders' => $withSales, 'item_sales' => $sales, 'voided' => $voided,
                'average_order' => $withSales ? intdiv($sales, $withSales) : 0,
                'tips' => (int) $tipsByOrder->filter(fn ($t, $orderId) => $tipWaiter[$orderId] === $waiterId)->sum(),
            ];
        })->sortByDesc('item_sales')->values();

        $cashiers = $money->payments->groupBy('recorded_by')->map(fn ($ps, $userId) => [
            'name' => $names[$userId] ?? '—', 'payments' => $ps->count(),
            'cash' => (int) $ps->where('method', 'cash')->sum('amount'), 'momo' => (int) $ps->where('method', 'momo')->sum('amount'),
            'card' => (int) $ps->where('method', 'card')->sum('amount'), 'received' => (int) $ps->sum('amount'),
            'reversed' => (int) $money->reversals->where('reversed_by', $userId)->sum('amount'),
        ])->sortByDesc('received')->values();

        return ['cards' => [], 'tables' => [
            $this->table('waiters', ['name' => 'text', 'orders' => 'int', 'item_sales' => 'money', 'average_order' => 'money', 'voided' => 'money', 'tips' => 'money'], $waiters, true),
            $this->table('cashiers', ['name' => 'text', 'payments' => 'int', 'cash' => 'money', 'momo' => 'money', 'card' => 'money', 'received' => 'money', 'reversed' => 'money'], $cashiers, true),
        ]];
    }

    // ── Money ──

    private function payments(string $from, string $to): array
    {
        $money = MoneyPeriod::between($from, $to);
        $t = $money->totals();
        $rows = collect($t['by_method'])->map(fn ($m, $method) => ['method' => $method, ...$m])->values();

        return [
            'cards' => [$this->card('received', $t['received']), $this->card('reversed', $t['reversed']), $this->card('collected', $t['net']), $this->card('tips', $t['tips'])],
            'tables' => [$this->table('by_method', ['method' => 'text', 'count' => 'int', 'received' => 'money', 'tips' => 'money', 'reversed' => 'money', 'net' => 'money'], $rows, true, translate: ['method'])],
        ];
    }

    private function discounts(string $from, string $to): array
    {
        $period = SalesPeriod::between($from, $to);
        $orders = $period->orders->keyBy('id');
        $names = User::query()->pluck('name', 'id');
        $rows = $period->active->filter(fn (Bill $b) => $b->discount > 0)->sortBy('id')->map(fn (Bill $b) => [
            'date' => $orders[$b->order_id]->business_date->toDateString(), 'bill' => $b->label(), 'table' => $orders[$b->order_id]->table?->name,
            'discount' => $b->discount_type === 'percent' ? $b->discount_value.' %' : 'RWF', 'amount' => $b->discount,
            'reason' => $b->discount_reason, 'by' => $names[$b->discount_by] ?? '—',
        ])->values();
        $byPerson = $rows->groupBy('by')->map(fn ($g, $by) => ['by' => $by, 'bills' => $g->count(), 'amount' => $g->sum('amount')])->values();

        return [
            'cards' => [$this->card('discounts', (int) $rows->sum('amount')), $this->card('bills', $rows->count(), 'int')],
            'tables' => [
                $this->table('discounted_bills', ['date' => 'date', 'bill' => 'text', 'table' => 'text', 'discount' => 'text', 'amount' => 'money', 'reason' => 'text', 'by' => 'text'], $rows, true),
                $this->table('by_person', ['by' => 'text', 'bills' => 'int', 'amount' => 'money'], $byPerson, true),
            ],
        ];
    }

    private function promotions(string $from, string $to): array
    {
        $r = $this->promotions->between($from, $to);
        $rows = collect($r['rules'])->flatMap(fn ($rule) => collect($rule['lines'])->map(fn ($l) => [
            'promotion' => $rule['rule'], 'event' => $rule['event'], 'presented_by' => $rule['sponsor'], 'item' => $l['item'],
            'units' => $l['units'], 'menu_price' => $l['base_price'], 'price_charged' => $l['unit_price'], 'sales' => $l['sales'], 'absorbed' => $l['absorbed'],
        ]));

        return [
            'cards' => [$this->card('absorbed', $r['total_absorbed']), $this->card('units', $r['units'], 'int')],
            'tables' => [
                $this->table('promotions', ['promotion' => 'text', 'event' => 'text', 'presented_by' => 'text', 'item' => 'text', 'units' => 'int', 'menu_price' => 'money', 'price_charged' => 'money', 'sales' => 'money', 'absorbed' => 'money'], $rows->values(), true),
                $this->table('corrections', ['business_date' => 'date', 'summary' => 'text'], collect($r['corrections'])->map(fn ($c) => ['business_date' => $c['business_date'], 'summary' => $c['summary']])),
            ],
            'notes' => ['promotions'],
        ];
    }

    private function voids(string $from, string $to): array
    {
        $voids = OrderItemVoid::query()->with(['voider:id,name', 'reviewer:id,name', 'order:id,number,dining_table_id', 'order.table:id,name'])
            ->whereBetween('business_date', [$from, $to])->orderBy('id')->get();
        $rows = $voids->map(fn (OrderItemVoid $v) => [
            'time' => $v->created_at->toIso8601String(), 'order' => $v->order->number, 'table' => $v->order->table?->name, 'item' => $v->item_name,
            'qty' => $v->qty, 'amount' => $v->amount, 'reason' => trim($v->reason.' '.$v->note), 'disposition' => $v->disposition ?? 'no_stock', 'by' => $v->voider->name,
            'review' => $v->review_status === 'rejected' ? ($v->reinstated_item_id ? 'rejected_recovered' : 'rejected_lost') : $v->review_status,
            'reviewed_by' => $v->reviewer?->name ?? '—',
        ]);
        $group = fn (string $key) => $rows->groupBy($key)->map(fn ($g, $k) => [$key => $k, 'count' => $g->count(), 'amount' => $g->sum('amount')])->sortByDesc('amount')->values();

        return [
            'cards' => [$this->card('voided', (int) $voids->sum('amount')), $this->card('voids', $voids->count(), 'int'),
                $this->card('wasted', (int) $voids->where('disposition', 'waste')->sum('amount'))],
            'tables' => [
                $this->table('voids', ['time' => 'datetime', 'order' => 'int', 'table' => 'text', 'item' => 'text', 'qty' => 'int', 'amount' => 'money', 'reason' => 'text', 'disposition' => 'text', 'by' => 'text', 'review' => 'text', 'reviewed_by' => 'text'], $rows, true, translate: ['disposition', 'review']),
                $this->table('by_reason', ['reason' => 'text', 'count' => 'int', 'amount' => 'money'], $voids->groupBy('reason')->map(fn ($g, $k) => ['reason' => $k, 'count' => $g->count(), 'amount' => (int) $g->sum('amount')])->sortByDesc('amount')->values(), true),
                $this->table('by_person', ['by' => 'text', 'count' => 'int', 'amount' => 'money'], $group('by'), true),
            ],
        ];
    }

    private function refunds(string $from, string $to): array
    {
        $row = fn (PaymentReversal $r) => [
            'date' => $r->business_date->toDateString(), 'bill' => $r->bill?->label(), 'method' => $r->method, 'amount' => $r->amount,
            'reason' => $r->reason, 'refund_status' => $r->refund_status, 'reference' => $r->refund_reference, 'by' => $r->reverser?->name,
        ];
        $inPeriod = PaymentReversal::query()->with(['bill', 'reverser:id,name'])->whereBetween('business_date', [$from, $to])->orderBy('id')->get();
        $outstanding = PaymentReversal::query()->with(['bill', 'reverser:id,name'])->whereIn('refund_status', PaymentReversal::REFUND_OPEN)->orderBy('id')->get();
        $columns = ['date' => 'date', 'bill' => 'text', 'method' => 'text', 'amount' => 'money', 'reason' => 'text', 'refund_status' => 'text', 'reference' => 'text', 'by' => 'text'];

        return [
            'cards' => [$this->card('reversed', (int) $inPeriod->sum('amount')), $this->card('reversals', $inPeriod->count(), 'int'),
                $this->card('refunds_outstanding', (int) $outstanding->sum('amount'))],
            'tables' => [
                $this->table('reversals', $columns, $inPeriod->map($row), true, translate: ['method', 'refund_status']),
                $this->table('outstanding_refunds', $columns, $outstanding->map($row), true, translate: ['method', 'refund_status']),
            ],
        ];
    }

    private function electronic(string $from, string $to): array
    {
        [$start, $end] = $this->window($from, $to);
        $payments = Payment::query()->with(['bill', 'recorder:id,name'])->whereIn('method', ['momo', 'card'])
            ->whereBetween('created_at', [$start, $end])->orderBy('id')->get();
        $incidents = ReconciliationIncident::query()->with('resolver:id,name')
            ->where(fn ($q) => $q->whereBetween('created_at', [$start, $end])->orWhere('status', 'open'))->orderBy('id')->get();
        $rows = $payments->map(fn (Payment $p) => [
            'time' => $p->created_at->toIso8601String(), 'bill' => $p->bill?->label(), 'method' => $p->method, 'amount' => $p->amount,
            'status' => $p->status, 'source' => $p->confirmation_source, 'reference' => $p->provider_reference, 'failure' => $p->failure_reason, 'by' => $p->recorder?->name,
        ]);
        $byStatus = $rows->groupBy(fn ($r) => $r['method'].'|'.$r['status'])->map(fn ($g) => [
            'method' => $g->first()['method'], 'status' => $g->first()['status'], 'count' => $g->count(), 'amount' => $g->sum('amount'),
        ])->sortBy(['method', 'status'])->values();

        return [
            'cards' => [
                $this->card('confirmed', (int) $payments->where('status', 'confirmed')->sum('amount')),
                $this->card('pending_now', Payment::query()->reserving()->count(), 'int'),
                $this->card('failed', $payments->whereIn('status', ['failed', 'expired'])->count(), 'int'),
                $this->card('confirmed_without_reference', $payments->where('status', 'confirmed')->whereNull('provider_reference')->count(), 'int'),
                $this->card('open_incidents', $incidents->where('status', 'open')->count(), 'int'),
            ],
            'tables' => [
                $this->table('by_status', ['method' => 'text', 'status' => 'text', 'count' => 'int', 'amount' => 'money'], $byStatus, true, translate: ['method', 'status']),
                $this->table('electronic_payments', ['time' => 'datetime', 'bill' => 'text', 'method' => 'text', 'amount' => 'money', 'status' => 'text', 'source' => 'text', 'reference' => 'text', 'failure' => 'text', 'by' => 'text'], $rows, true, translate: ['method', 'status']),
                $this->table('incidents', ['time' => 'datetime', 'provider' => 'text', 'kind' => 'text', 'reference' => 'text', 'status' => 'text', 'resolution' => 'text', 'by' => 'text'], $incidents->map(fn (ReconciliationIncident $i) => [
                    'time' => $i->created_at->toIso8601String(), 'provider' => $i->provider, 'kind' => $i->kind, 'reference' => $i->reference,
                    'status' => $i->status, 'resolution' => $i->resolution_note ?? $i->resolution, 'by' => $i->resolver?->name,
                ])),
            ],
        ];
    }

    // ── Operations ──

    private function print(string $from, string $to): array
    {
        [$start, $end] = $this->window($from, $to);
        $jobs = PrintJob::query()->whereBetween('created_at', [$start, $end])->where('kind', '!=', 'test')->get();
        $printers = Printer::query()->pluck('name', 'id');
        $rows = $jobs->groupBy('printer_id')->map(function ($g, $printerId) use ($printers) {
            $printed = $g->where('status', 'printed')->filter(fn ($j) => $j->printed_at !== null);
            $waits = $printed->map(fn ($j) => max(0, $j->printed_at->getTimestamp() - $j->created_at->getTimestamp()))->sort()->values();

            return [
                'printer' => $printers[$printerId] ?? '—', 'jobs' => $g->count(), 'printed' => $printed->count(),
                'failed' => $g->where('status', 'dead')->count(), 'rerouted' => $g->whereNotNull('origin_job_id')->count(),
                'cancelled' => $g->where('status', 'cancelled')->count(), 'reprints' => $g->where('copy_no', '>', 0)->count(),
                'waiting' => $g->whereIn('status', ['queued', 'sending'])->count(),
                'median_seconds' => $waits->isEmpty() ? null : $waits[intdiv($waits->count(), 2)],
            ];
        })->sortBy('printer')->values();
        $failures = $jobs->where('status', 'dead')->sortBy('id')->map(fn (PrintJob $j) => [
            'time' => $j->created_at->toIso8601String(), 'printer' => $printers[$j->printer_id] ?? '—', 'kind' => $j->kind,
            'attempts' => $j->attempts, 'error' => $j->last_error, 'handled' => $j->rerouted_to_job_id ? 'rerouted' : 'not_rerouted',
        ])->values();

        return [
            'cards' => [$this->card('jobs', $jobs->count(), 'int'), $this->card('failed', $jobs->where('status', 'dead')->count(), 'int'),
                $this->card('waiting', $jobs->whereIn('status', ['queued', 'sending'])->count(), 'int')],
            'tables' => [
                $this->table('by_printer', ['printer' => 'text', 'jobs' => 'int', 'printed' => 'int', 'failed' => 'int', 'rerouted' => 'int', 'cancelled' => 'int', 'reprints' => 'int', 'waiting' => 'int', 'median_seconds' => 'int'], $rows),
                $this->table('failures', ['time' => 'datetime', 'printer' => 'text', 'kind' => 'text', 'attempts' => 'int', 'error' => 'text', 'handled' => 'text'], $failures, translate: ['kind', 'handled']),
            ],
        ];
    }

    private function shifts(string $from, string $to): array
    {
        [$start, $end] = $this->window($from, $to);
        $shifts = Shift::query()->with('user:id,name')->whereBetween('opened_at', [$start, $end])->orderBy('opened_at')->get()->map(function (Shift $s) {
            $sum = $this->shifts->summary($s);

            return [
                'name' => $s->user->name, 'opened' => $sum['opened_at'], 'closed' => $sum['closed_at'], 'status' => $s->status,
                'float' => $sum['opening_float'], 'cash' => $sum['totals']['cash']['amount'], 'momo' => $sum['totals']['momo']['amount'], 'card' => $sum['totals']['card']['amount'],
                'expected_cash' => $sum['expected_cash'], 'counted_cash' => $sum['counted_cash'], 'variance' => $sum['variance'],
            ];
        });
        $closes = DayClose::query()->with('closer:id,name')->whereBetween('business_date', [$from, $to])->orderBy('business_date')->get()->map(fn (DayClose $c) => [
            'date' => $c->business_date->toDateString(), 'closed' => $c->closed_at->toIso8601String(), 'by' => $c->closer->name,
            'net_sales' => $c->snapshot['sales']['net'], 'collected' => $c->snapshot['money']['net'], 'cash_variance' => $c->cash_variance,
        ]);

        return [
            'cards' => [$this->card('shifts', $shifts->count(), 'int'), $this->card('cash_variance', (int) $shifts->sum('variance')), $this->card('days_closed', $closes->count(), 'int')],
            'tables' => [
                $this->table('shifts', ['name' => 'text', 'opened' => 'datetime', 'closed' => 'datetime', 'status' => 'text', 'float' => 'money', 'cash' => 'money', 'momo' => 'money', 'card' => 'money', 'expected_cash' => 'money', 'counted_cash' => 'money', 'variance' => 'money'], $shifts->values(), true, translate: ['status']),
                $this->table('day_closes', ['date' => 'date', 'closed' => 'datetime', 'by' => 'text', 'net_sales' => 'money', 'collected' => 'money', 'cash_variance' => 'money'], $closes, true),
            ],
        ];
    }

    // ── Helpers ──

    /**
     * Item sales grouped by $key: units sent, units voided, units sold, value (sent − voided), share of the total.
     *
     * @return array{0: Collection, 1: int}
     */
    private function itemLines(SalesPeriod $period, callable $key, callable $labels): array
    {
        $voidsByLine = $period->voids->groupBy('order_item_id');
        $groups = $period->sent->groupBy($key)->map(function ($lines) use ($voidsByLine, $labels) {
            $voidedUnits = (int) $lines->sum(fn ($l) => $voidsByLine->get($l->id)?->sum('qty') ?? 0);
            $voided = (int) $lines->sum(fn ($l) => $voidsByLine->get($l->id)?->sum('amount') ?? 0);
            $sent = (int) $lines->sum('qty');

            return [...$labels($lines->first()), 'sent' => $sent, 'voided_units' => $voidedUnits, 'sold' => $sent - $voidedUnits,
                'item_sales' => (int) $lines->sum(fn ($l) => $l->qty * $l->unit_price) - $voided];
        });
        $total = (int) $groups->sum('item_sales');

        return [$groups->map(fn ($r) => [...$r, 'share' => $total > 0 ? intdiv($r['item_sales'] * 10_000, $total) : 0])
            ->sortByDesc('item_sales')->values(), $total];
    }

    /** @return array<int, string> department names by id */
    private function departmentNames(): array
    {
        return $this->departmentNames ??= Department::query()->pluck('name', 'id')->all();
    }

    private ?array $departmentNames = null;

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} from the start of $from's business day to the end of $to's */
    private function window(string $from, string $to): array
    {
        return [BusinessDay::window($from)[0], BusinessDay::window($to)[1]];
    }

    private function card(string $key, int $value, string $type = 'money'): array
    {
        return ['key' => $key, 'value' => $value, 'type' => $type];
    }

    /**
     * @param  array<string, string>  $columns  key => type
     * @param  list<string>  $translate  text columns whose values are codes the screen translates
     */
    private function table(string $key, array $columns, Collection $rows, bool $totals = false, array $translate = []): array
    {
        $sum = null;
        if ($totals) {
            $sum = collect($columns)->filter(fn ($t, $k) => in_array($t, ['money', 'int'], true) && ! in_array($k, ['order', 'median_seconds', 'average_order', 'menu_price', 'price_charged'], true))
                ->map(fn ($t, $k) => (int) $rows->sum($k))->all();
        }

        return [
            'key' => $key,
            'columns' => collect($columns)->map(fn ($type, $k) => ['key' => $k, 'type' => $type, 'translate' => in_array($k, $translate, true)])->values()->all(),
            'rows' => $rows->values()->all(),
            'totals' => $sum,
        ];
    }
}
