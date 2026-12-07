<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Billing\DayCloseService;
use App\Services\Pricing\PromotionReport;
use App\Support\BusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Phase 9: every report checked against the authoritative figures (day close, PromotionReport, the rows).
 * Day: order 1 = standard order (2 Brochette + 3 Primus + 1 Cake = 13 500 + 10 %) paid cash;
 *      order 2 = 4 Primus, 1 voided as waste, 10 % discount; 1 000 by MoMo reversed (refund still due), 4 455 cash.
 */
class ReportsTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private string $date;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->travelTo(now(BusinessDay::TIMEZONE)->setTime(19, 0));
        $this->boss = $this->owner();
        $this->date = $this->serviceDay();
    }

    private function serviceDay(): string
    {
        $order1 = $this->sentOrder();
        $bill1 = $this->actingAs($this->waiterUser)->billOrder($order1)->json('bills.0.id');
        $this->openShift($this->cashier, 10_000);
        $this->pay($bill1, 'cash', 14_850, ['tip' => 500])->assertCreated();

        $order2 = $this->openOrder($this->boss, $this->t2);
        $this->addLine($order2, $this->primus, 4);
        $this->send($order2);
        $line = OrderItem::where('order_id', $order2)->sole();
        $this->actingAs($this->supervisor)->voidLine($order2, $line->id, 1, ['disposition' => 'waste'])->assertCreated();
        $billId = $this->billOrder($order2)->json('bills.0.id');
        $this->actingAs($this->manager)->postJson("/api/bills/{$billId}/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Regular'])->assertOk();
        $bill = Bill::where('order_id', $order2)->where('status', 'open')->sole();
        $this->openShift($this->supervisor);
        // 1 000 by MoMo, reversed while the bill is still open (refund still due), then the rest in cash.
        $momo = $this->actingAs($this->supervisor)->pay($bill->id, 'momo', 1_000)->json('id');
        $this->postJson("/api/payments/{$momo}/confirm", ['provider_reference' => 'MP-DAY-1'])->assertOk();
        $this->reverse($momo, 1_000)->assertCreated();
        $this->pay($bill->id, 'cash', 4_455)->assertCreated();

        return BusinessDay::today();
    }

    private function report(string $name, ?string $from = null, ?string $to = null): array
    {
        return $this->getJson("/api/reports/{$name}?from=".($from ?? $this->date).'&to='.($to ?? $from ?? $this->date))->assertOk()->json();
    }

    private function table(array $report, string $key): array
    {
        return collect($report['tables'])->firstWhere('key', $key);
    }

    private function card(array $report, string $key): int
    {
        return collect($report['cards'])->firstWhere('key', $key)['value'];
    }

    public function test_sales_reports_add_up_to_the_day_close_figures(): void
    {
        $this->actingAs($this->boss);
        $close = app(DayCloseService::class)->report($this->date);
        $itemSales = $close['sales']['gross'] - $close['sales']['voided']; // 18 000

        $summary = $this->report('summary');
        $this->assertSame($close['sales']['net'], $this->card($summary, 'net_sales'));
        $this->assertSame($close['money']['net'], $this->card($summary, 'collected'));
        $this->assertSame(intdiv($close['sales']['net'], 2), $this->card($summary, 'average_order'));
        $lines = collect($this->table($summary, 'sales')['rows'])->pluck('amount', 'line');
        $this->assertSame([$close['sales']['gross'], -1_500, -450, 1_755, $close['sales']['net']], [$lines['gross'], $lines['voided'], $lines['discounts'], $lines['service_charge'], $lines['net']]);
        $this->assertSame($close['sales']['net'], $this->table($summary, 'by_day')['rows'][0]['net_sales']);

        $items = $this->report('items');
        $this->assertSame($itemSales, $this->table($items, 'by_item')['totals']['item_sales']);
        $primus = collect($this->table($items, 'by_item')['rows'])->firstWhere('item', 'Primus');
        $this->assertSame([7, 1, 6, 9_000, 'Bar'], [$primus['sent'], $primus['voided_units'], $primus['sold'], $primus['item_sales'], $primus['department']]);
        $this->assertEqualsWithDelta(10_000, collect($this->table($items, 'by_item')['rows'])->sum('share'), 3, 'shares add up to 100 % (each rounded down to 0.01 %)');

        $this->assertSame($itemSales, $this->table($this->report('departments'), 'by_department')['totals']['item_sales']);
        $this->assertSame($itemSales, $this->table($this->report('hours'), 'by_hour')['totals']['item_sales']);
        $this->assertSame($close['money']['received'], $this->table($this->report('hours'), 'by_hour')['totals']['collected']);

        $staff = $this->report('staff');
        $this->assertSame($itemSales, $this->table($staff, 'waiters')['totals']['item_sales']);
        $this->assertSame(500, $this->table($staff, 'waiters')['totals']['tips']);
        $cashiers = collect($this->table($staff, 'cashiers')['rows'])->keyBy('name');
        $this->assertSame([14_850, 1_000, 1_000], [$cashiers[$this->cashier->name]['cash'], $cashiers[$this->supervisor->name]['momo'], $cashiers[$this->supervisor->name]['reversed']]);
    }

    public function test_money_reports_match_payments_refunds_and_discounts(): void
    {
        $this->actingAs($this->boss);
        $close = app(DayCloseService::class)->report($this->date);

        $methods = collect($this->table($this->report('payments'), 'by_method')['rows'])->keyBy('method');
        foreach (['cash', 'momo', 'card'] as $m) {
            $this->assertSame($close['money']['by_method'][$m]['net'], $methods[$m]['net'], $m);
        }

        $discounts = $this->report('discounts');
        $this->assertSame($close['sales']['discounts'], $this->card($discounts, 'discounts'));
        $this->assertSame(['10 %', 450, 'Regular', $this->manager->name], array_values(array_intersect_key($this->table($discounts, 'discounted_bills')['rows'][0], array_flip(['discount', 'amount', 'reason', 'by']))));

        $refunds = $this->report('refunds');
        $this->assertSame([1_000, 1_000], [$this->card($refunds, 'reversed'), $this->card($refunds, 'refunds_outstanding')]);
        $this->assertSame('refund_due', $this->table($refunds, 'outstanding_refunds')['rows'][0]['refund_status']);

        $electronic = $this->report('electronic');
        $this->assertSame(1_000, $this->card($electronic, 'confirmed'));
        $this->assertSame('MP-DAY-1', $this->table($electronic, 'electronic_payments')['rows'][0]['reference']);
        $this->assertSame(0, $this->card($electronic, 'confirmed_without_reference'));

        $voids = $this->report('voids');
        $this->assertSame([(int) OrderItemVoid::sum('amount'), 0], [$this->card($voids, 'voided'), $this->card($voids, 'wasted')], 'nothing with counted stock was wasted');
        $this->assertSame('no_stock', $this->table($voids, 'voids')['rows'][0]['disposition']);
        $this->assertSame($this->supervisor->name, $this->table($voids, 'voids')['rows'][0]['by']);
    }

    public function test_promotions_print_and_shift_reports_reuse_their_sources(): void
    {
        $this->actingAs($this->boss);
        $promotions = $this->report('promotions');
        $this->assertSame(app(PromotionReport::class)->between($this->date, $this->date)['total_absorbed'], $this->card($promotions, 'absorbed'));
        $this->assertSame(['promotions'], $promotions['notes']);

        $print = $this->report('print');
        $this->assertSame(PrintJob::where('kind', '!=', 'test')->count(), $this->card($print, 'jobs'));
        $kitchen = collect($this->table($print, 'by_printer')['rows'])->firstWhere('printer', 'Kitchen printer');
        $this->assertSame(PrintJob::where('printer_id', $this->kitchenPrinter->id)->count(), $kitchen['jobs']);

        $shifts = $this->report('shifts');
        $this->assertSame(2, $this->card($shifts, 'shifts'));
        $this->assertSame(14_850, collect($this->table($shifts, 'shifts')['rows'])->firstWhere('name', $this->cashier->name)['cash']);
    }

    public function test_a_range_is_the_sum_of_its_days(): void
    {
        $this->travelTo(now()->addDay());
        $this->flushSession(); // a new day, a new sign-in
        $tomorrow = BusinessDay::today();
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->cake, 2);
        $this->send($orderId)->assertCreated();

        $this->actingAs($this->boss);
        $days = collect([$this->date, $tomorrow])->map(fn ($d) => app(DayCloseService::class)->report($d)['sales']['net']);
        $range = $this->report('summary', $this->date, $tomorrow);
        $this->assertSame($days->sum(), $this->card($range, 'net_sales'));
        $this->assertSame($days->all(), collect($this->table($range, 'by_day')['rows'])->pluck('net_sales')->all());
        $this->assertSame(6_000 + 13_500 - 1_500 + 4_000, $this->table($this->report('items', $this->date, $tomorrow), 'by_item')['totals']['item_sales']);
    }

    public function test_each_report_needs_its_own_permission(): void
    {
        $sales = $this->userWith(['reports.sales'], 'Sales viewer');
        $this->actingAs($sales);
        $this->getJson("/api/reports/summary?from={$this->date}")->assertOk();
        foreach (['departments', 'discounts', 'promotions', 'voids', 'payments', 'refunds', 'electronic', 'print', 'shifts'] as $name) {
            $this->getJson("/api/reports/{$name}?from={$this->date}")->assertForbidden();
        }
        $this->actingAs($this->userWith(['reports.payments'], 'Money viewer'))->getJson("/api/reports/electronic?from={$this->date}")->assertOk();
        $this->actingAs($this->waiterUser)->getJson("/api/reports/summary?from={$this->date}")->assertForbidden();
        $this->actingAs($this->cashier)->getJson("/api/reports/payments?from={$this->date}")->assertForbidden();

        $this->actingAs($this->boss);
        $this->getJson('/api/reports/nonsense')->assertNotFound();
        $this->getJson('/api/reports/summary?from=2026-01-01&to=2027-06-01')->assertUnprocessable();
        $this->getJson('/api/reports/summary?from=2026-02-01&to=2026-01-01')->assertUnprocessable();
        $this->getJson('/api/reports/sponsors?from=2026-01-01&to=2026-01-31')->assertOk(); // the Promotions screen still works
    }

    public function test_the_dashboard_shows_owner_figures_only_to_those_allowed(): void
    {
        $this->actingAs($this->boss);
        $dash = $this->getJson('/api/dashboard')->assertOk()->json();
        $this->assertSame(['Primus', 'Brochette'], array_slice(array_column($dash['top_items'], 'item'), 0, 2));
        $this->assertSame(app(DayCloseService::class)->report($this->date)['sales']['net'], end($dash['trend'])['net_sales']);
        $this->assertSame(1_000, $dash['refunds_today']['reversed']);
        $this->assertArrayHasKey('departments', $dash);
        $this->assertArrayHasKey('staff', $dash);

        foreach ([$this->waiterUser, $this->cashier] as $user) {
            $own = $this->actingAs($user)->getJson('/api/dashboard')->assertOk()->json();
            foreach (['sales', 'trend', 'top_items', 'departments', 'staff', 'refunds_today', 'voids_today', 'electronic_issues'] as $key) {
                $this->assertArrayNotHasKey($key, $own, "{$user->name} must not see {$key}");
            }
        }
    }
}
