<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Receipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 5: amending a paid bill (orders.amend_paid). The original paid bill is 14 850 RWF. */
class AmendmentTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private int $orderId;

    private int $billId;

    private int $paymentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->orderId = $this->sentOrder();
        $this->billId = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0.id');
        $this->openShift($this->cashier);
        $this->paymentId = $this->pay($this->billId, 'cash', 14_850, ['tendered' => 15_000])->json('id');
        $this->openShift($this->supervisor);
    }

    private function start(): array
    {
        return $this->actingAs($this->supervisor)->postJson("/api/bills/{$this->billId}/amend", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'Cake was not served',
        ])->assertCreated()->json();
    }

    public function test_starting_keeps_the_paid_bill_and_credits_the_new_version(): void
    {
        $a = $this->start();

        $this->assertSame([0, 14_850, 14_850], [$a['difference'], $a['current_total'], $a['net_paid']]);
        $this->assertSame('amending', Order::find($this->orderId)->status);
        $this->assertSame('free', DiningTable::find($this->t1->id)->status, 'the table is not taken back');
        $original = Bill::find($this->billId);
        $this->assertSame(['superseded', 14_850], [$original->status, $original->paid_total]);
        $this->assertNotNull(Receipt::where('bill_id', $this->billId)->first(), 'the original receipt stays');
        $this->assertSame('amendment', Bill::find($a['current_bill_id'])->origin);
        $this->assertNotNull(AuditLog::where('action', 'order.amendment_started')->first());

        // The table can be used by new customers meanwhile.
        $this->actingAs($this->waiterUser)->postJson("/api/tables/{$this->t1->id}/order")->assertCreated();
    }

    public function test_removing_an_item_refunds_the_difference_and_prints_an_amended_receipt(): void
    {
        $a = $this->start();
        $cake = OrderItem::where('order_id', $this->orderId)->where('item_name', 'Cake')->sole();

        $after = $this->postJson("/api/amendments/{$a['id']}/items/{$cake->id}/remove", [
            'client_uuid' => (string) Str::uuid(), 'qty' => 1, 'void_reason_id' => $this->changedMind->id, 'disposition' => 'return_to_stock',
        ])->assertOk()->json();
        // 11 500 + 10 % = 12 650; 14 850 paid → 2 200 to give back.
        $this->assertSame([12_650, -2_200], [$after['current_total'], $after['difference']]);

        $this->postJson("/api/amendments/{$a['id']}/finish")->assertStatus(409)->assertJsonPath('code', 'amendment_to_refund');
        $this->reverse($this->paymentId, 2_200, ['reason' => 'Cake not served'])->assertCreated();

        $done = $this->postJson("/api/amendments/{$a['id']}/finish")->assertOk()->json();
        $this->assertSame(['completed', 12_650], [$done['status'], $done['final_total']]);
        $this->assertSame('paid', Order::find($this->orderId)->status);
        $final = Bill::find($a['current_bill_id']);
        $final = Bill::where('number', $final->number)->orderByDesc('version')->first();
        $this->assertSame(['paid', 12_650, 12_650], [$final->status, $final->total, $final->netPaid()]);

        $receipt = Receipt::where('bill_id', $final->id)->sole();
        $this->assertTrue($receipt->payload['amended']);
        $this->assertEquals([['method' => 'cash', 'amount' => 2_200, 'status' => 'cash_returned']], $receipt->payload['reversals']);
        $this->assertSame(2, Receipt::count(), 'original receipt + amended receipt');

        $payment = Payment::find($this->paymentId);
        $this->assertSame([14_850, 'confirmed', $this->billId], [$payment->amount, $payment->status, $payment->bill_id], 'the original payment is never rewritten');
        $this->assertSame(1, $cake->fresh()->voided_qty);
        $this->assertNotNull(AuditLog::where('action', 'order.amendment_completed')->first());
    }

    public function test_adding_a_forgotten_item_collects_the_difference(): void
    {
        $a = $this->start();
        $after = $this->postJson("/api/amendments/{$a['id']}/items", [
            'client_uuid' => (string) Str::uuid(), 'item_id' => $this->primus->id, 'qty' => 2,
        ])->assertOk()->json();
        $this->assertSame(3_300, $after['difference']); // 2 × 1 500 + 10 %

        $this->postJson("/api/amendments/{$a['id']}/finish")->assertStatus(409)->assertJsonPath('code', 'amendment_to_collect');
        $this->pay($after['current_bill_id'], 'cash', 3_301)->assertJsonValidationErrors('amount');
        $this->pay($after['current_bill_id'], 'cash', 3_300)->assertCreated();
        $this->assertSame('amending', Order::find($this->orderId)->status, 'finishing stays an explicit step');

        $this->postJson("/api/amendments/{$a['id']}/finish")->assertOk()->assertJsonPath('final_total', 18_150);
        $this->assertSame('paid', Order::find($this->orderId)->status);
        $this->assertSame(1, OrderItem::whereNotNull('amendment_id')->count());
    }

    public function test_a_manual_price_in_an_amendment_needs_the_override_permission(): void
    {
        $a = $this->start();
        $this->postJson("/api/amendments/{$a['id']}/items", ['client_uuid' => (string) Str::uuid(), 'item_id' => $this->primus->id, 'qty' => 1, 'unit_price' => 1])
            ->assertForbidden();
    }

    public function test_only_permitted_people_amend_and_only_paid_bills(): void
    {
        $this->actingAs($this->cashier)->postJson("/api/bills/{$this->billId}/amend", ['client_uuid' => (string) Str::uuid(), 'reason' => 'x'])->assertForbidden();
        $this->actingAs($this->supervisor)->postJson("/api/bills/{$this->billId}/amend", ['client_uuid' => (string) Str::uuid()])->assertJsonValidationErrors('reason');

        $a = $this->start();
        $this->postJson("/api/bills/{$this->billId}/amend", ['client_uuid' => (string) Str::uuid(), 'reason' => 'again'])->assertStatus(409);
        $this->assertSame(1, OrderAmendment::count());
        $this->postJson("/api/amendments/{$a['id']}/finish")->assertOk();
        $this->postJson("/api/amendments/{$a['id']}/finish")->assertStatus(409)->assertJsonPath('code', 'amendment_closed');

        // An unpaid bill is changed the normal way, not amended.
        $orderB = $this->openOrder($this->owner(), $this->t2);
        $this->addLine($orderB, $this->primus);
        $this->send($orderB);
        $billB = $this->billOrder($orderB)->json('bills.0.id');
        $this->actingAs($this->supervisor)->postJson("/api/bills/{$billB}/amend", ['client_uuid' => (string) Str::uuid(), 'reason' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'amend_only_paid');
    }

    public function test_ordinary_voids_are_refused_while_the_order_is_being_amended(): void
    {
        $this->start();
        $line = OrderItem::where('order_id', $this->orderId)->where('item_name', 'Primus')->sole();
        $this->voidLine($this->orderId, $line->id, 1)->assertStatus(409)->assertJsonPath('code', 'order_being_amended');
    }
}
