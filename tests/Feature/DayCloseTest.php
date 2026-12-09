<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\CarryOver;
use App\Models\DayClose;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Shift;
use App\Support\BusinessDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 5: business-day report, reconciliation and close (Africa/Kigali, day starts 05:00). */
class DayCloseTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->travelTo(now(BusinessDay::TIMEZONE)->setTime(19, 0)); // an evening service
    }

    /** Pays the standard order on T1 in cash, closes the cashier's shift exactly. */
    private function quietDay(): string
    {
        $orderId = $this->sentOrder();
        $billId = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id');
        $shiftId = $this->openShift($this->cashier, 10_000);
        $this->pay($billId, 'cash', 14_850)->assertCreated();
        $this->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 24_850])->assertOk();

        return Order::find($orderId)->business_date->toDateString();
    }

    private function closeDay(string $date, ?string $uuid = null)
    {
        return $this->postJson('/api/day-close', ['business_date' => $date, 'client_uuid' => $uuid ?? (string) Str::uuid(), 'note' => 'Good night']);
    }

    public function test_the_report_separates_sales_money_voids_and_reconciles(): void
    {
        // Order 1 (T1): standard 14 850, paid cash.
        $date = $this->quietDay();
        // Order 2 (T2): 4 Primus, one voided (waste), 10 % discount, paid by MoMo; then 1 000 reversed and refunded.
        $order2 = $this->openOrder($this->owner(), $this->t2);
        $this->addLine($order2, $this->primus, 4);
        $this->send($order2);
        $line = OrderItem::where('order_id', $order2)->sole();
        $this->actingAs($this->supervisor)->voidLine($order2, $line->id, 1, ['disposition' => 'waste'])->assertCreated();
        $billId = $this->billOrder($order2)->json('bills.0.id');
        $this->actingAs($this->manager)->postJson("/api/bills/{$billId}/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Regular']);
        $bill = Bill::where('order_id', $order2)->where('status', 'open')->sole(); // 4 500 − 450 + 405 = 4 455
        $shift = $this->openShift($this->supervisor);
        $momo = $this->actingAs($this->supervisor)->pay($bill->id, 'momo', 4_455)->json('id');
        $this->postJson("/api/payments/{$momo}/confirm", ['provider_reference' => 'MP-DAY-1'])->assertOk();

        $report = $this->actingAs($this->supervisor)->getJson('/api/day-close?date='.$date)->assertOk()->json('report');

        $this->assertSame([
            'orders' => 2, 'gross' => 13_500 + 6_000, 'voided' => 1_500, 'discounts' => 450, 'service_charge' => 1_350 + 405,
            'net' => 13_500 + 6_000 - 1_500 - 450 + 1_755, 'billed' => 14_850 + 4_455, 'not_billed' => 0,
            'paid' => 14_850 + 4_455, 'outstanding' => 0,
        ], $report['sales']);
        $this->assertSame([14_850, 4_455, 0], [$report['money']['by_method']['cash']['received'], $report['money']['by_method']['momo']['received'], $report['money']['reversed']]);
        $this->assertSame(['return_to_stock' => 0, 'waste' => 0, 'no_stock' => 1_500, 'count' => 1, 'to_review' => 1, 'rejected' => 0], $report['voids'], 'the item has no counted stock; the void waits for review');
        $this->assertTrue($report['reconciliation']['ok'], implode('; ', $report['reconciliation']['problems']));
        $this->assertSame(['open_shifts', 'voids_to_review'], $report['blockers'], 'the supervisor\'s drawer is still open; the void waits');

        $void = $line->voids()->sole();
        $this->actingAs($this->userWith(['voids.approve'], 'Reviewer'))->postJson("/api/voids/{$void->id}/approve")->assertOk();
        $this->actingAs($this->supervisor)->postJson("/api/shifts/{$shift}/close", ['counted_cash' => 10_000])->assertOk();
        $this->closeDay($date)->assertCreated()->assertJsonPath('cash_variance', 0);
    }

    public function test_open_orders_pending_payments_and_open_drawers_block_the_close(): void
    {
        $date = $this->quietDay();
        $orderId = $this->openOrder($this->owner(), $this->t2);
        $this->addLine($orderId, $this->primus);
        $this->send($orderId);

        $this->actingAs($this->supervisor);
        $this->closeDay($date)->assertStatus(409)->assertJsonPath('code', 'day_cannot_close');
        $report = $this->getJson('/api/day-close?date='.$date)->json('report');
        $this->assertSame(['unresolved_orders'], $report['blockers']);
        $this->assertSame(1_500, $report['unresolved'][0]['outstanding']);

        // Billed and paid by MoMo, still pending: blocks too.
        $billId = $this->billOrder($orderId)->json('bills.0.id');
        $shift = $this->openShift($this->supervisor);
        $momo = $this->pay($billId, 'momo', 1_650)->json('id');
        $this->assertContains('pending_payments', $this->getJson('/api/day-close?date='.$date)->json('report.blockers'));

        $this->postJson("/api/payments/{$momo}/confirm", ['provider_reference' => 'MP-X'])->assertOk();
        $this->assertSame(['open_shifts'], $this->getJson('/api/day-close?date='.$date)->json('report.blockers'));
        $this->postJson("/api/shifts/{$shift}/close", ['counted_cash' => 10_000])->assertOk();

        $this->closeDay($date)->assertCreated();
        $this->assertSame(0, DayClose::first()->snapshot['sales']['outstanding']);
    }

    public function test_only_the_owner_can_carry_an_open_tab_over_with_a_reason(): void
    {
        $date = $this->quietDay();
        $owner = $this->owner();
        $tab = $this->openOrder($owner, $this->t2);
        $this->addLine($tab, $this->primus, 2);
        $this->send($tab);

        $this->actingAs($this->supervisor)->postJson('/api/day-close/carry-over', ['business_date' => $date, 'order_ids' => [$tab], 'reason' => 'Regular pays tomorrow'])
            ->assertStatus(409)->assertJsonPath('code', 'owner_only');
        $this->actingAs($owner)->postJson('/api/day-close/carry-over', ['business_date' => $date, 'order_ids' => [$tab]])->assertJsonValidationErrors('reason');
        $this->postJson('/api/day-close/carry-over', ['business_date' => $date, 'order_ids' => [$tab], 'reason' => 'Regular pays tomorrow'])->assertOk()
            ->assertJsonPath('report.can_close', true);
        $this->assertSame(3_000, CarryOver::sole()->outstanding);

        $this->closeDay($date)->assertCreated();
        $snapshot = DayClose::first()->snapshot;
        $this->assertSame(3_000, $snapshot['sales']['outstanding']);
        $this->assertTrue($snapshot['unresolved'][0]['carried_over']);
        $this->assertNotNull(AuditLog::where('action', 'order.carried_over')->first());
        $this->assertSame('open', Order::find($tab)->status, 'the tab stays open on the next day');
    }

    public function test_a_day_closes_once_and_never_changes(): void
    {
        $date = $this->quietDay();
        $uuid = (string) Str::uuid();
        $this->actingAs($this->supervisor);

        $id = $this->closeDay($date, $uuid)->assertCreated()->json('id');
        $this->closeDay($date, $uuid)->assertCreated()->assertJsonPath('id', $id); // same request replayed
        $this->closeDay($date)->assertStatus(409)->assertJsonPath('code', 'day_closed');
        $this->assertSame(1, DayClose::count());

        $close = DayClose::find($id);
        foreach ([fn () => $close->update(['cash_variance' => 5]), fn () => $close->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A closed day was changed.');
            } catch (LogicException) {
            }
        }
        // Corrections are notes, never edits.
        $this->postJson("/api/day-closes/{$id}/notes", ['note' => 'Cake refund made on the next day, see amendment'])->assertCreated()
            ->assertJsonPath('notes.0.note', 'Cake refund made on the next day, see amendment');
        $this->assertSame(1, AuditLog::where('action', 'day.closed')->count());
    }

    public function test_a_closed_day_stays_the_same_after_menu_and_settings_change(): void
    {
        $date = $this->quietDay();
        $this->actingAs($this->supervisor)->closeDay($date)->assertCreated();
        $before = $this->getJson('/api/day-close?date='.$date)->json('report');

        $this->brochette->update(['base_price' => 99_000, 'name' => 'Renamed']);
        Setting::current()->update(['service_charge_percent' => 25, 'venue_name' => 'New name']);
        $this->cashier->update(['name' => 'Someone else']);

        $this->assertSame($before, $this->getJson('/api/day-close?date='.$date)->json('report'));
        $this->assertSame(14_850, $before['sales']['billed']);
    }

    public function test_business_days_follow_kigali_time_and_the_start_hour(): void
    {
        $this->travelTo(now(BusinessDay::TIMEZONE)->setTime(1, 30)); // 01:30 belongs to yesterday's service
        $yesterday = now(BusinessDay::TIMEZONE)->subDay()->toDateString();
        $orderId = $this->openOrder($this->owner(), $this->t1);
        $this->assertSame($yesterday, Order::find($orderId)->business_date->toDateString());

        $this->travelTo(now(BusinessDay::TIMEZONE)->setTime(5, 1));
        $this->assertSame(now(BusinessDay::TIMEZONE)->toDateString(), BusinessDay::today());
    }

    public function test_after_an_early_close_new_activity_goes_to_the_next_day(): void
    {
        $date = $this->quietDay();
        $this->actingAs($this->supervisor)->closeDay($date)->assertCreated();

        $orderId = $this->openOrder($this->owner(), $this->t2);
        $this->assertSame(now(BusinessDay::TIMEZONE)->addDay()->toDateString(), Order::find($orderId)->business_date->toDateString());
    }

    public function test_cash_discrepancies_are_shown_and_recorded(): void
    {
        $orderId = $this->sentOrder();
        $billId = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id');
        $shiftId = $this->openShift($this->cashier, 10_000);
        $this->pay($billId, 'cash', 14_850)->assertCreated();
        $this->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 24_000, 'note' => 'Short 850, recount tomorrow'])->assertOk();

        $date = Order::find($orderId)->business_date->toDateString();
        $report = $this->actingAs($this->supervisor)->getJson('/api/day-close?date='.$date)->json('report');
        $this->assertSame([24_850, 24_000, -850], [$report['cash']['expected'], $report['cash']['counted'], $report['cash']['variance']]);
        $this->assertSame('Short 850, recount tomorrow', $report['cash']['shifts'][0]['note']);
        $this->closeDay($date)->assertCreated()->assertJsonPath('cash_variance', -850);
    }

    public function test_an_earlier_unclosed_day_must_be_closed_first(): void
    {
        $first = $this->quietDay();
        $this->travel(1)->days();
        $this->app['session.store']->flush(); // a new day, a new login (the idle logout ended the old session)
        $orderId = $this->openOrder($this->owner(), $this->t2);
        $second = Order::find($orderId)->business_date->toDateString();
        $this->assertNotSame($first, $second);

        $this->actingAs($this->supervisor)->getJson('/api/day-close?date='.$second)->assertJsonPath('report.earlier_open_day', $first);
        $this->getJson('/api/day-close')->assertJsonPath('report.business_date', $first, 'the next day to close is the oldest');
    }

    public function test_day_close_routes_refuse_people_without_permission(): void
    {
        $date = $this->quietDay();
        $this->actingAs($this->cashier);
        $this->getJson('/api/day-close')->assertForbidden();
        $this->getJson('/api/day-closes')->assertForbidden();
        $this->getJson('/api/corrections')->assertForbidden();
        $this->closeDay($date)->assertForbidden();
        $this->postJson('/api/day-close/carry-over', ['business_date' => $date, 'order_ids' => [1], 'reason' => 'x'])->assertForbidden();
        $this->assertSame(0, DayClose::count());

        $viewer = $this->userWith(['reports.dayclose'], 'Accountant');
        $this->actingAs($viewer)->getJson('/api/day-close')->assertOk();
        $this->closeDay($date)->assertForbidden();
    }

    public function test_corrections_list_shows_voids_and_reversals_of_the_day(): void
    {
        $orderId = $this->sentOrder();
        $line = OrderItem::where('order_id', $orderId)->where('item_name', 'Cake')->sole();
        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 1)->assertCreated();
        $date = Order::find($orderId)->business_date->toDateString();

        $this->getJson('/api/corrections?date='.$date)->assertOk()
            ->assertJsonPath('voids.0.item_name', 'Cake')->assertJsonPath('voids.0.reason', 'Customer changed mind')->assertJsonCount(0, 'reversals');
        $this->assertSame(0, Shift::count());
    }
}
