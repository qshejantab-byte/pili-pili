<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\Setting;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 4: bills, versions, discounts, service charge and splitting. */
class BillingTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
    }

    public function test_a_bill_uses_the_sent_lines_and_adds_the_service_charge(): void
    {
        $orderId = $this->sentOrder();

        $res = $this->actingAs($this->waiterUser)->billOrder($orderId)->assertCreated();
        $bill = $res->json('bills.0');
        $this->assertSame([13_500, 0, 1_350, 14_850], [$bill['subtotal'], $bill['discount'], $bill['service_charge'], $bill['total']]);
        $this->assertSame('10', $bill['service_charge_percent']);
        $this->assertMatchesRegularExpression('/^B\d{6}-0001$/', $bill['number']);
        $this->assertSame(['Brochette', 'Primus', 'Cake'], array_column($bill['lines'], 'item_name'));
        $this->assertSame('billed', Order::find($orderId)->status);
        $this->assertSame('billed', $this->t1->fresh()->status);

        $job = PrintJob::where('kind', 'bill')->sole();
        $this->assertSame($this->cashierPrinter->id, $job->printer_id);
        $this->assertSame(14_850, $job->payload['total']);
        $this->assertSame(14_850, $job->payload['balance']);
        $this->assertNotNull(AuditLog::where('action', 'bill.created')->first());
        $this->assertNotNull(AuditLog::where('action', 'bill.printed')->first());
    }

    public function test_bills_keep_the_price_of_the_moment_the_item_was_ordered(): void
    {
        $orderId = $this->sentOrder();
        $this->brochette->update(['base_price' => 99_999]);
        $this->primus->update(['base_price' => 1]);

        $this->actingAs($this->waiterUser)->billOrder($orderId)->assertCreated()->assertJsonPath('bills.0.subtotal', 13_500);
    }

    public function test_billing_needs_everything_sent_and_something_to_bill(): void
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->billOrder($orderId)->assertStatus(409)->assertJsonPath('code', 'nothing_to_bill');
        $this->addLine($orderId, $this->brochette);
        $this->billOrder($orderId)->assertStatus(409)->assertJsonPath('code', 'unsent_items');
        $this->assertSame(0, Bill::count());
    }

    public function test_printing_the_bill_twice_does_not_create_two_bills(): void
    {
        $orderId = $this->sentOrder();
        $uuid = (string) Str::uuid();

        $this->actingAs($this->waiterUser)->billOrder($orderId, ['client_uuid' => $uuid])->assertCreated();
        $this->billOrder($orderId, ['client_uuid' => $uuid])->assertOk()->assertJsonCount(1, 'bills');
        $this->billOrder($orderId)->assertOk(); // nothing new to bill
        $this->assertSame(1, Bill::count());
        $this->assertSame(1, PrintJob::where('kind', 'bill')->count());
    }

    public function test_items_added_after_the_bill_make_a_new_version_with_the_same_number(): void
    {
        $orderId = $this->sentOrder();
        $v1 = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');

        $this->addLine($orderId, $this->isombe)->assertOk();
        $this->assertSame('open', Order::find($orderId)->status, 'reopened');
        $this->assertSame('occupied', $this->t1->fresh()->status);
        $this->assertNotNull(AuditLog::where('action', 'order.reopened')->first());
        $this->send($orderId)->assertCreated();

        $bills = $this->billOrder($orderId)->assertCreated()->json('bills');
        $v2 = collect($bills)->firstWhere('status', 'open');
        $this->assertSame($v1['number'], $v2['number']);
        $this->assertSame(2, $v2['version']);
        $this->assertSame(16_000, $v2['subtotal']);
        $this->assertSame(17_600, $v2['total']);
        $this->assertSame('superseded', Bill::find($v1['id'])->status, 'the old version is kept, marked superseded');
        $this->assertSame(1, Bill::where('order_id', $orderId)->whereIn('status', ['open', 'paid'])->count());
    }

    public function test_items_added_after_a_payment_go_on_an_extra_bill(): void
    {
        $orderId = $this->sentOrder();
        $first = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');
        $this->openShift($this->cashier);
        $this->pay($first['id'], 'cash', 5_000)->assertCreated();

        $this->actingAs($this->waiterUser);
        $this->addLine($orderId, $this->isombe);
        $this->send($orderId);
        $bills = $this->billOrder($orderId)->assertCreated()->json('bills');

        $this->assertCount(2, $bills);
        $this->assertSame('open', Bill::find($first['id'])->status, 'the paid-into bill is untouched');
        $extra = collect($bills)->firstWhere('origin', 'supplement');
        $this->assertNotSame($first['number'], $extra['number']);
        $this->assertSame([2_500, 2_750], [$extra['subtotal'], $extra['total']]);
    }

    public function test_discounts_need_permission_a_reason_and_make_a_new_version(): void
    {
        $orderId = $this->sentOrder();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');

        $this->actingAs($this->cashier)->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Regular'])->assertForbidden();

        $this->actingAs($this->manager);
        $this->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'percent', 'value' => 10])->assertJsonValidationErrors('reason');
        $this->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'percent', 'value' => 150, 'reason' => 'x'])->assertJsonValidationErrors('value');
        $this->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'amount', 'value' => 13_501, 'reason' => 'x'])->assertJsonValidationErrors('value');

        $v2 = collect($this->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Regular customer'])
            ->assertOk()->json('bills'))->firstWhere('status', 'open');
        // 13 500 − 1 350 = 12 150; service 10 % of 12 150 = 1 215; total 13 365.
        $this->assertSame([1_350, 1_215, 13_365, 2], [$v2['discount'], $v2['service_charge'], $v2['total'], $v2['version']]);
        $log = AuditLog::where('action', 'bill.discounted')->sole();
        $this->assertSame(14_850, $log->before['total']);
        $this->assertSame(13_365, $log->after['total']);
        $this->assertSame($this->manager->id, $log->user_id);

        $v3 = collect($this->postJson("/api/bills/{$v2['id']}/discount", ['type' => null])->assertOk()->json('bills'))->firstWhere('status', 'open');
        $this->assertSame(14_850, $v3['total']);
    }

    public function test_the_service_charge_can_be_removed_only_when_the_venue_allows_it(): void
    {
        $orderId = $this->sentOrder();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');

        $this->postJson("/api/bills/{$bill['id']}/service-charge", ['waived' => true])->assertStatus(409)->assertJsonPath('code', 'service_charge_required');

        Setting::current()->update(['service_charge_optional' => true]);
        $v2 = collect($this->postJson("/api/bills/{$bill['id']}/service-charge", ['waived' => true])->assertOk()->json('bills'))->firstWhere('status', 'open');
        $this->assertSame([0, 13_500, true], [$v2['service_charge'], $v2['total'], $v2['service_charge_waived']]);
        $this->assertNotNull(AuditLog::where('action', 'bill.service_charge_removed')->first());

        $v3 = collect($this->postJson("/api/bills/{$v2['id']}/service-charge", ['waived' => false])->json('bills'))->firstWhere('status', 'open');
        $this->assertSame(14_850, $v3['total']);
    }

    public function test_a_bill_with_a_payment_can_no_longer_change(): void
    {
        $orderId = $this->sentOrder();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'momo', 1_000)->assertCreated(); // pending counts

        $this->actingAs($this->manager)->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'amount', 'value' => 100, 'reason' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'bill_has_payments');
        $line = BillLine::where('bill_id', $bill['id'])->first();
        $this->actingAs($this->cashier)->postJson("/api/bills/{$bill['id']}/split", ['client_uuid' => (string) Str::uuid(), 'parts' => [[['line_id' => $line->id, 'qty' => 1]], [['line_id' => $line->id, 'qty' => 1]]]])
            ->assertStatus(409);
    }

    // ── Splitting ──

    public function test_split_by_items_and_quantities_adds_up_to_the_original_exactly(): void
    {
        $orderId = $this->sentOrder();
        $original = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');
        $this->actingAs($this->manager)->postJson("/api/bills/{$original['id']}/discount", ['type' => 'amount', 'value' => 1_001, 'reason' => 'Late food']);
        $bill = $this->activeBill($orderId);
        $lines = $bill->lines->keyBy('item_name');

        $parts = [
            [['line_id' => $lines['Brochette']->id, 'qty' => 1], ['line_id' => $lines['Primus']->id, 'qty' => 3]],
            [['line_id' => $lines['Brochette']->id, 'qty' => 1], ['line_id' => $lines['Cake']->id, 'qty' => 1]],
        ];
        $uuid = (string) Str::uuid();
        $res = $this->actingAs($this->cashier)->postJson("/api/bills/{$bill->id}/split", ['client_uuid' => $uuid, 'parts' => $parts])->assertCreated();

        $open = collect($res->json('bills'))->where('status', 'open')->values();
        $this->assertCount(2, $open);
        $this->assertSame([8_000, 5_500], $open->pluck('subtotal')->all());
        $this->assertSame($bill->discount, $open->sum('discount'), 'discount shared exactly');
        $this->assertSame($bill->service_charge, $open->sum('service_charge'), 'service charge shared exactly');
        $this->assertSame($bill->total, $open->sum('total'), 'customers pay exactly the original total');
        $this->assertSame('superseded', $bill->fresh()->status);
        $this->assertTrue($open->every(fn ($b) => $b['origin'] === 'split' && $b['origin_bill_id'] === $bill->id));
        $this->assertSame(2, PrintJob::where('kind', 'bill')->whereIn('bill_id', $open->pluck('id'))->count(), 'each customer gets a bill');

        // Every sent unit is on exactly one active bill.
        foreach (OrderItem::where('order_id', $orderId)->get() as $item) {
            $this->assertSame($item->qty, (int) BillLine::whereIn('bill_id', $open->pluck('id'))->where('order_item_id', $item->id)->sum('qty'));
        }

        // Pressing Split twice does nothing more.
        $this->postJson("/api/bills/{$bill->id}/split", ['client_uuid' => $uuid, 'parts' => $parts])->assertCreated();
        $this->assertSame(2, Bill::where('origin', 'split')->count());
        $this->assertNotNull(AuditLog::where('action', 'bill.split')->first());
    }

    public function test_an_invalid_split_changes_nothing(): void
    {
        $orderId = $this->sentOrder();
        $bill = Bill::findOrFail($this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id'));
        $lines = $bill->lines->keyBy('item_name');
        $this->actingAs($this->cashier);
        $split = fn (array $parts) => $this->postJson("/api/bills/{$bill->id}/split", ['client_uuid' => (string) Str::uuid(), 'parts' => $parts]);

        // A Primus left out.
        $split([[['line_id' => $lines['Brochette']->id, 'qty' => 2], ['line_id' => $lines['Primus']->id, 'qty' => 2]], [['line_id' => $lines['Cake']->id, 'qty' => 1]]])
            ->assertJsonValidationErrors('parts');
        // A Brochette billed twice.
        $split([[['line_id' => $lines['Brochette']->id, 'qty' => 2], ['line_id' => $lines['Primus']->id, 'qty' => 3]], [['line_id' => $lines['Brochette']->id, 'qty' => 1], ['line_id' => $lines['Cake']->id, 'qty' => 1]]])
            ->assertJsonValidationErrors('parts');
        // One part only, an unknown line, a zero quantity.
        $split([[['line_id' => $lines['Brochette']->id, 'qty' => 2]]])->assertJsonValidationErrors('parts');
        $split([[['line_id' => 999999, 'qty' => 1]], [['line_id' => $lines['Cake']->id, 'qty' => 1]]])->assertJsonValidationErrors('parts');
        $split([[['line_id' => $lines['Cake']->id, 'qty' => 0]], [['line_id' => $lines['Cake']->id, 'qty' => 1]]])->assertUnprocessable();

        $this->assertSame(1, Bill::count(), 'no partial split left behind');
        $this->assertSame('open', $bill->fresh()->status);
    }

    public function test_splitting_needs_the_split_permission(): void
    {
        $orderId = $this->sentOrder();
        $bill = Bill::findOrFail($this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id'));
        $line = $bill->lines->first();

        $this->postJson("/api/bills/{$bill->id}/split", ['client_uuid' => (string) Str::uuid(), 'parts' => [[['line_id' => $line->id, 'qty' => 1]], [['line_id' => $line->id, 'qty' => 1]]]])
            ->assertForbidden();
    }

    public function test_odd_amounts_still_reconcile_to_the_last_franc(): void
    {
        $this->assertSame([334, 333, 333], Money::allocate(1_000, [1, 1, 1]));
        $this->assertSame([0, 0, 0], Money::allocate(0, [5, 3, 2]));
        $this->assertSame([7, 0], Money::allocate(7, [0, 0]));
        $this->assertSame(1_001, array_sum(Money::allocate(1_001, [3_333, 3_334, 1])));
        $this->assertSame(1_000, Money::percentOf(10_000, 1_000));
        $this->assertSame(1, Money::percentOf(5, 1_000), '0.5 rounds half up');
        $this->assertSame(1_250, Money::percentToBasisPoints('12.5'));
        $this->assertSame(1_000, Money::percentToBasisPoints(10.0));

        for ($i = 0; $i < 50; $i++) {
            $total = random_int(0, 1_000_000);
            $weights = array_map(fn () => random_int(0, 50_000), range(1, random_int(2, 6)));
            $this->assertSame($total, array_sum(Money::allocate($total, $weights)));
        }
    }

    public function test_bills_and_their_lines_can_never_be_edited_or_deleted(): void
    {
        $orderId = $this->sentOrder();
        $bill = Bill::findOrFail($this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id'));

        foreach ([
            fn () => $bill->update(['total' => 1]),
            fn () => $bill->lines()->first()->update(['qty' => 9]),
            fn () => $bill->delete(),
            fn () => $bill->forceFill(['status' => 'open'])->save() && $bill->forceFill(['status' => 'paid'])->save() && $bill->forceFill(['status' => 'open'])->save(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A bill was changed.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(14_850, $bill->fresh()->total);
    }

    public function test_bill_routes_refuse_people_without_access(): void
    {
        $orderId = $this->sentOrder();
        $bill = Bill::findOrFail($this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id'));
        $outsider = $this->userWith(['bills.print', 'bills.reprint', 'payments.take', 'tables.view_assigned'], 'Other waiter');

        $this->actingAs($outsider);
        $this->getJson("/api/orders/{$orderId}/billing")->assertForbidden();
        $this->billOrder($orderId)->assertForbidden();
        $this->postJson("/api/bills/{$bill->id}/print")->assertForbidden();
        $this->pay($bill->id, 'cash', 100)->assertForbidden();

        $nobody = $this->userWith(['tables.view_all'], 'Viewer');
        $this->actingAs($nobody);
        foreach ([
            ['GET', "/api/orders/{$orderId}/billing"], ['POST', "/api/orders/{$orderId}/bills"], ['POST', "/api/bills/{$bill->id}/discount"],
            ['POST', "/api/bills/{$bill->id}/service-charge"], ['POST', "/api/bills/{$bill->id}/split"], ['POST', "/api/bills/{$bill->id}/print"],
            ['POST', "/api/bills/{$bill->id}/receipt/print"], ['GET', "/api/bills/{$bill->id}/preview"], ['POST', "/api/bills/{$bill->id}/payments"],
            ['GET', '/api/payments/pending'], ['POST', '/api/shifts'], ['GET', '/api/shifts/current'],
        ] as [$method, $uri]) {
            $this->json($method, $uri)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->getJson("/api/orders/{$orderId}/billing")->assertUnauthorized();
    }

    public function test_reprinting_a_bill_needs_the_reprint_permission(): void
    {
        $orderId = $this->sentOrder();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');

        $this->postJson("/api/bills/{$bill['id']}/print")->assertForbidden(); // the waiter may print, not reprint
        $this->actingAs($this->cashier)->postJson("/api/bills/{$bill['id']}/print")->assertCreated()->assertJsonPath('copy', 1);
        $this->assertSame(1, PrintJob::where('kind', 'bill')->latest('id')->first()->payload['copy']);
    }

    public function test_preview_shows_the_bill_text(): void
    {
        $orderId = $this->sentOrder();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');

        $lines = $this->getJson("/api/bills/{$bill['id']}/preview")->assertOk()->json('lines');
        $this->assertContains('BILL', array_map('trim', $lines));
        $this->assertTrue(collect($lines)->contains(fn ($l) => str_starts_with($l, 'TOTAL') && str_ends_with($l, '14,850 RWF')));
    }

    public function test_tables_billed_on_the_floor(): void
    {
        $orderId = $this->sentOrder();
        $this->actingAs($this->waiterUser)->billOrder($orderId);
        $this->assertSame('billed', DiningTable::find($this->t1->id)->status);
        $this->getJson('/api/pos/tables')->assertJsonPath('data.0.status', 'billed')->assertJsonPath('data.0.order.status', 'billed');
    }
}
