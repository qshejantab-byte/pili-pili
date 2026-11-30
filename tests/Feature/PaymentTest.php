<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PrintJob;
use App\Models\Receipt;
use App\Models\Setting;
use App\Services\Billing\BillTicketBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 4: payments, change, pending card/MoMo, settlement, receipts. The standard bill is 14 850 RWF. */
class PaymentTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private int $orderId;

    private int $billId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->orderId = $this->sentOrder();
        $this->billId = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0.id');
    }

    public function test_taking_payments_needs_an_open_shift(): void
    {
        $this->actingAs($this->cashier);
        $this->pay($this->billId, 'cash', 14_850, ['tendered' => 20_000])->assertStatus(409)->assertJsonPath('code', 'no_open_shift');
        $this->assertSame(0, Payment::count());
    }

    public function test_full_cash_payment_gives_change_closes_the_order_frees_the_table_and_prints_the_receipt(): void
    {
        $this->openShift($this->cashier);

        $res = $this->pay($this->billId, 'cash', 14_850, ['tendered' => 20_000])->assertCreated();
        $res->assertJsonPath('status', 'confirmed')->assertJsonPath('change', 5_150)->assertJsonPath('tendered', 20_000);

        $bill = Bill::find($this->billId);
        $this->assertSame(['paid', 14_850], [$bill->status, $bill->paid_total]);
        $this->assertSame('paid', Order::find($this->orderId)->status);
        $this->assertSame('free', DiningTable::find($this->t1->id)->status);

        $receipt = Receipt::where('bill_id', $this->billId)->sole();
        $this->assertSame(14_850, $receipt->payload['total']);
        $this->assertEquals([['method' => 'cash', 'amount' => 14_850, 'tip' => 0, 'tendered' => 20_000, 'change' => 5_150, 'reference' => null]], $receipt->payload['payments']);
        $job = PrintJob::where('kind', 'receipt')->sole();
        $this->assertSame($this->cashierPrinter->id, $job->printer_id);
        $this->assertSame(0, $job->payload['copy']);

        foreach (['payment.recorded', 'bill.paid', 'order.paid', 'receipt.printed'] as $action) {
            $this->assertNotNull(AuditLog::where('action', $action)->first(), $action);
        }
        $this->assertSame($this->cashier->id, AuditLog::where('action', 'payment.recorded')->first()->user_id);
    }

    public function test_partial_payments_keep_a_correct_balance_and_overpayment_is_refused(): void
    {
        $this->openShift($this->cashier);

        $this->pay($this->billId, 'cash', 10_000)->assertCreated();
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('bills.0.balance', 4_850)->assertJsonPath('bills.0.available', 4_850);

        $this->pay($this->billId, 'cash', 4_851)->assertJsonValidationErrors('amount');
        $this->pay($this->billId, 'cash', 0)->assertJsonValidationErrors('amount');
        $this->pay($this->billId, 'cash', -5)->assertJsonValidationErrors('amount');
        $this->pay($this->billId, 'cash', 4_850, ['tendered' => 4_000])->assertJsonValidationErrors('tendered');
        $this->assertSame('billed', Order::find($this->orderId)->status, 'not paid while a balance remains');
        $this->assertSame('billed', DiningTable::find($this->t1->id)->status, 'table kept while a balance remains');

        $this->pay($this->billId, 'cash', 4_850)->assertCreated()->assertJsonPath('change', 0);
        $this->assertSame('paid', Bill::find($this->billId)->status);
        $this->pay($this->billId, 'cash', 1)->assertStatus(409)->assertJsonPath('code', 'bill_paid');
    }

    public function test_momo_stays_pending_until_a_confirmer_checks_it_and_cannot_be_self_confirmed_by_the_cashier(): void
    {
        $this->openShift($this->cashier);

        $momo = $this->pay($this->billId, 'momo', 10_000, ['payer_phone' => '+250 788 123 456'])->assertCreated()->assertJsonPath('status', 'pending');
        $this->getJson("/api/orders/{$this->orderId}/billing")
            ->assertJsonPath('bills.0.paid_total', 0)->assertJsonPath('bills.0.pending_total', 10_000)->assertJsonPath('bills.0.available', 4_850);
        $this->pay($this->billId, 'cash', 4_851)->assertJsonValidationErrors('amount'); // the pending amount is reserved
        $this->pay($this->billId, 'cash', 4_850)->assertCreated();
        $this->assertSame('open', Bill::find($this->billId)->status, 'pending money is not money received');
        $this->assertSame('billed', Order::find($this->orderId)->status);

        // A cashier cannot declare an electronic payment received.
        $this->postJson('/api/payments/'.$momo->json('id').'/confirm', ['provider_reference' => 'MP123'])->assertForbidden();
        $this->assertNotNull(AuditLog::where('action', 'access.denied')->where('user_id', $this->cashier->id)->first());

        $this->actingAs($this->manager)->getJson('/api/payments/pending')->assertOk()->assertJsonPath('data.0.id', $momo->json('id'));
        $this->postJson('/api/payments/'.$momo->json('id').'/confirm', ['provider_reference' => 'mp-261130-4821'])->assertOk()
            ->assertJsonPath('status', 'confirmed')->assertJsonPath('confirmation_source', 'manual')->assertJsonPath('provider_reference', 'MP-261130-4821');

        $this->assertSame('paid', Bill::find($this->billId)->status);
        $this->assertSame('paid', Order::find($this->orderId)->status);
        $receipt = Receipt::where('bill_id', $this->billId)->sole();
        $this->assertSame(['momo', 'cash'], array_column($receipt->payload['payments'], 'method'));
        $this->assertSame('***4821', $receipt->payload['payments'][0]['reference']);
        $this->assertSame($this->manager->id, AuditLog::where('action', 'payment.confirmed')->sole()->user_id);
    }

    public function test_card_confirmation_needs_a_unique_reference(): void
    {
        $this->openShift($this->cashier);
        $a = $this->pay($this->billId, 'card', 5_000)->json('id');
        $b = $this->pay($this->billId, 'card', 5_000)->json('id');

        $this->actingAs($this->manager);
        $this->postJson("/api/payments/{$a}/confirm", [])->assertJsonValidationErrors('provider_reference');
        $this->postJson("/api/payments/{$a}/confirm", ['provider_reference' => 'TRM-0001'])->assertOk();
        $this->postJson("/api/payments/{$b}/confirm", ['provider_reference' => 'trm-0001'])->assertJsonValidationErrors('provider_reference');
        $this->assertSame('pending', Payment::find($b)->status);
        $this->postJson("/api/payments/{$a}/confirm", ['provider_reference' => 'TRM-0001'])->assertStatus(409)->assertJsonPath('code', 'payment_not_pending');
    }

    public function test_failed_cancelled_and_expired_payments_free_the_amount(): void
    {
        $this->openShift($this->cashier);
        $failed = $this->pay($this->billId, 'momo', 5_000)->json('id');
        $cancelled = $this->pay($this->billId, 'card', 5_000)->json('id');
        $expiring = $this->pay($this->billId, 'momo', 4_850)->json('id');
        $this->pay($this->billId, 'cash', 1)->assertJsonValidationErrors('amount'); // all reserved

        $other = $this->userWith(self::CASHIER, 'Cashier 2');
        $this->actingAs($other)->postJson("/api/payments/{$cancelled}/cancel")->assertForbidden(); // not theirs
        $this->actingAs($this->cashier)->postJson("/api/payments/{$cancelled}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson("/api/payments/{$failed}/fail", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->manager)->postJson("/api/payments/{$failed}/fail", ['reason' => 'Customer had no balance'])->assertOk()->assertJsonPath('status', 'failed');

        $this->travel(Payment::PENDING_MINUTES + 1)->minutes();
        $this->actingAs($this->cashier);
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('bills.0.available', 14_850);
        $this->pay($this->billId, 'cash', 14_850)->assertCreated();
        $this->assertSame('expired', Payment::find($expiring)->status);
        $this->assertNotNull(AuditLog::where('action', 'payment.expired')->first());

        // The bill is now paid: the late MoMo cannot be confirmed on top of it.
        $this->actingAs($this->manager)->postJson("/api/payments/{$expiring}/confirm", ['provider_reference' => 'LATE1'])
            ->assertStatus(409)->assertJsonPath('code', 'payment_exceeds_balance');
        $this->assertSame(14_850, Bill::find($this->billId)->paid_total);
    }

    public function test_a_late_but_real_momo_can_still_be_confirmed_while_the_bill_has_room(): void
    {
        $this->openShift($this->cashier);
        $momo = $this->pay($this->billId, 'momo', 14_850)->json('id');
        $this->travel(20)->minutes();

        $this->actingAs($this->manager)->postJson("/api/payments/{$momo}/confirm", ['provider_reference' => 'MP-LATE'])->assertOk();
        $this->assertSame('paid', Bill::find($this->billId)->status);
    }

    public function test_a_repeated_payment_request_is_recorded_once(): void
    {
        $this->openShift($this->cashier);
        $uuid = (string) Str::uuid();

        $this->pay($this->billId, 'cash', 5_000, ['client_uuid' => $uuid])->assertCreated();
        $this->pay($this->billId, 'cash', 5_000, ['client_uuid' => $uuid])->assertOk();
        $this->assertSame(1, Payment::count());
        $this->assertSame(5_000, Bill::find($this->billId)->paid_total);

        // The same id on another bill is a client error, never a silent success.
        $orderB = $this->openOrder($this->owner(), $this->t2);
        $this->addLine($orderB, $this->primus);
        $this->send($orderB);
        $billB = $this->billOrder($orderB)->json('bills.0.id');
        $this->actingAs($this->cashier)->pay($billB, 'cash', 100, ['client_uuid' => $uuid])->assertStatus(409)->assertJsonPath('code', 'duplicate_request');
    }

    public function test_payment_fields_cannot_be_manipulated(): void
    {
        $this->openShift($this->cashier);
        $this->pay($this->billId, 'momo', 1_000, ['tendered' => 5_000])->assertJsonValidationErrors('tendered');
        $this->pay($this->billId, 'cash', 1_000, ['provider_reference' => 'X'])->assertJsonValidationErrors('provider_reference');
        $this->pay($this->billId, 'bitcoin', 1_000)->assertJsonValidationErrors('method');
        $this->postJson("/api/bills/{$this->billId}/payments", ['client_uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 1.5])->assertJsonValidationErrors('amount');
        $this->postJson("/api/bills/{$this->billId}/payments", ['client_uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => '1.5'])->assertJsonValidationErrors('amount');
        $this->assertSame(0, Payment::count());

        $payment = Payment::find($this->pay($this->billId, 'cash', 1_000)->json('id'));
        foreach ([fn () => $payment->update(['amount' => 1]), fn () => $payment->update(['status' => 'failed']), fn () => $payment->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A payment was changed.');
            } catch (LogicException) {
            }
        }
    }

    public function test_tips_are_recorded_on_top_and_can_be_turned_off(): void
    {
        $this->openShift($this->cashier);
        $this->pay($this->billId, 'cash', 14_850, ['tip' => 1_000, 'tendered' => 20_000])->assertCreated()
            ->assertJsonPath('tip', 1_000)->assertJsonPath('change', 4_150);
        $this->assertSame(14_850, Bill::find($this->billId)->paid_total, 'the tip is not part of the bill');

        Setting::current()->update(['tips_enabled' => false]);
        $orderB = $this->openOrder($this->owner(), $this->t2);
        $this->addLine($orderB, $this->primus);
        $this->send($orderB);
        $billB = $this->billOrder($orderB)->json('bills.0.id');
        $this->actingAs($this->cashier)->pay($billB, 'cash', 100, ['tip' => 50])->assertJsonValidationErrors('tip');
    }

    public function test_split_bills_are_paid_separately_and_the_table_is_freed_only_at_the_end(): void
    {
        $bill = Bill::findOrFail($this->billId);
        $lines = $bill->lines->keyBy('item_name');
        $res = $this->actingAs($this->cashier)->postJson("/api/bills/{$bill->id}/split", ['client_uuid' => (string) Str::uuid(), 'parts' => [
            [['line_id' => $lines['Brochette']->id, 'qty' => 2]],
            [['line_id' => $lines['Primus']->id, 'qty' => 3], ['line_id' => $lines['Cake']->id, 'qty' => 1]],
        ]]);
        [$a, $b] = collect($res->json('bills'))->where('status', 'open')->values()->all();
        $this->openShift($this->cashier);

        $this->pay($a['id'], 'cash', $a['total'])->assertCreated();
        $this->assertSame('billed', Order::find($this->orderId)->status);
        $this->assertSame('billed', DiningTable::find($this->t1->id)->status);

        $this->pay($b['id'], 'cash', $b['total'])->assertCreated();
        $this->assertSame('paid', Order::find($this->orderId)->status);
        $this->assertSame('free', DiningTable::find($this->t1->id)->status);
        $this->assertSame(2, Receipt::count());
    }

    public function test_a_paid_order_takes_no_more_items(): void
    {
        $this->openShift($this->cashier);
        $this->pay($this->billId, 'cash', 14_850)->assertCreated();

        $this->actingAs($this->waiterUser);
        $this->addLine($this->orderId, $this->primus)->assertStatus(409)->assertJsonPath('code', 'order_not_open');
        $this->billOrder($this->orderId)->assertStatus(409)->assertJsonPath('code', 'order_paid');
        // The table can be opened for the next customer.
        $this->assertNotSame($this->orderId, $this->openOrder($this->waiterUser, $this->t1));
    }

    public function test_a_payment_on_a_replaced_bill_is_refused(): void
    {
        $this->openShift($this->cashier);
        $this->actingAs($this->manager)->postJson("/api/bills/{$this->billId}/discount", ['type' => 'amount', 'value' => 850, 'reason' => 'Promo']);

        $this->actingAs($this->cashier)->pay($this->billId, 'cash', 1_000)->assertStatus(409)->assertJsonPath('code', 'bill_superseded');
    }

    public function test_receipt_reprints_are_numbered_copies_of_the_same_content(): void
    {
        $this->openShift($this->cashier);
        $this->pay($this->billId, 'cash', 14_850, ['tendered' => 15_000]);

        $this->actingAs($this->waiterUser)->postJson("/api/bills/{$this->billId}/receipt/print")->assertForbidden();
        $this->actingAs($this->cashier);
        $this->postJson("/api/bills/{$this->billId}/receipt/print")->assertCreated()->assertJsonPath('copy', 1);
        $this->postJson("/api/bills/{$this->billId}/receipt/print")->assertCreated()->assertJsonPath('copy', 2);

        $jobs = PrintJob::where('kind', 'receipt')->orderBy('id')->get();
        $this->assertSame([0, 1, 2], $jobs->pluck('copy_no')->all());
        $strip = fn (array $p) => array_diff_key($p, ['copy' => 1]);
        $this->assertEquals($strip($jobs[0]->payload), $strip($jobs[2]->payload));
        $this->assertSame(2, AuditLog::where('action', 'receipt.reprinted')->count());

        $lines = $this->getJson("/api/bills/{$this->billId}/preview?type=receipt")->assertOk()->json('lines');
        $this->assertTrue(collect($lines)->contains(fn ($l) => str_starts_with($l, 'CHANGE') && str_ends_with($l, '150 RWF')));
    }

    public function test_a_failure_during_settlement_rolls_the_payment_back(): void
    {
        $this->openShift($this->cashier);
        $this->mock(BillTicketBuilder::class, function ($mock) {
            $mock->shouldReceive('content')->andThrow(new RuntimeException('disk full'));
        });

        $this->pay($this->billId, 'cash', 14_850)->assertStatus(500);

        $this->assertSame(0, Payment::count(), 'no half-recorded payment');
        $this->assertSame([0, 'open'], [Bill::find($this->billId)->paid_total, Bill::find($this->billId)->status]);
        $this->assertSame(0, Receipt::count());
        $this->assertSame('billed', Order::find($this->orderId)->status);
    }

    public function test_bill_without_a_cashier_printer_is_still_valid(): void
    {
        $this->cashierPrinter->update(['active' => false]);
        $orderB = $this->openOrder($this->owner(), $this->t2);
        $this->addLine($orderB, $this->primus);
        $this->send($orderB);

        $billB = $this->billOrder($orderB)->assertCreated()->json('bills.0.id');
        $this->assertSame(0, PrintJob::where('bill_id', $billB)->count());
        $this->postJson("/api/bills/{$billB}/print")->assertStatus(409)->assertJsonPath('code', 'no_cashier_printer');
    }
}
