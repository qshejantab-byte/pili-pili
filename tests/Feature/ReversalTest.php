<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Payment;
use App\Models\PaymentReversal;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 5: payment reversals. The standard bill is 14 850 RWF. */
class ReversalTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private int $orderId;

    private int $billId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->orderId = $this->sentOrder();
        $this->billId = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0.id');
        $this->openShift($this->supervisor, 5_000);
    }

    public function test_a_partial_cash_reversal_reopens_the_balance_and_leaves_the_drawer(): void
    {
        $paymentId = $this->pay($this->billId, 'cash', 10_000)->json('id');

        $this->reverse($paymentId, 3_000, ['reason' => 'Typed 10 000 instead of 7 000'])->assertCreated()
            ->assertJsonPath('refund_status', 'cash_returned')->assertJsonPath('amount', 3_000);

        $payment = Payment::find($paymentId);
        $this->assertSame([10_000, 3_000, 'confirmed'], [$payment->amount, $payment->reversed_total, $payment->status], 'the original payment is untouched');
        $bill = Bill::find($this->billId);
        $this->assertSame([10_000, 3_000, 7_000, 7_850], [$bill->paid_total, $bill->reversed_total, $bill->netPaid(), $bill->balance()]);
        $this->getJson('/api/shifts/current')->assertJsonPath('shift.expected_cash', 5_000 + 10_000 - 3_000)->assertJsonPath('shift.cash_reversed', 3_000);

        $log = AuditLog::where('action', 'payment.reversed')->sole();
        $this->assertSame($this->supervisor->id, $log->user_id);
        $this->assertSame(10_000, $log->before['bill_net_paid']);
        $this->assertSame(7_000, $log->after['bill_net_paid']);
    }

    public function test_momo_and_card_reversals_are_recorded_as_refunds_still_to_make(): void
    {
        $momo = $this->pay($this->billId, 'momo', 5_000)->json('id');
        $this->actingAs($this->supervisor)->postJson("/api/payments/{$momo}/confirm", ['provider_reference' => 'MP1'])->assertOk();

        $reversal = $this->reverse($momo, 5_000)->assertCreated()->assertJsonPath('refund_status', 'refund_due')->json('id');
        $this->postJson("/api/reversals/{$reversal}/refunded", ['refund_reference' => 'mp-refund-77'])->assertOk()
            ->assertJsonPath('refund_status', 'refunded')->assertJsonPath('refund_reference', 'MP-REFUND-77');
        $this->postJson("/api/reversals/{$reversal}/refunded", ['refund_reference' => 'again'])->assertStatus(409)->assertJsonPath('code', 'refund_not_due');
        $this->getJson('/api/shifts/current')->assertJsonPath('shift.expected_cash', 5_000, 'MoMo refunds never touch the drawer');
    }

    public function test_reversals_never_exceed_what_is_left_and_are_recorded_once(): void
    {
        $paymentId = $this->pay($this->billId, 'cash', 10_000)->json('id');
        $uuid = (string) Str::uuid();

        $this->reverse($paymentId, 10_001)->assertJsonValidationErrors('amount');
        $this->reverse($paymentId, 6_000, ['client_uuid' => $uuid])->assertCreated();
        $this->reverse($paymentId, 6_000, ['client_uuid' => $uuid])->assertOk(); // replayed
        $this->reverse($paymentId, 4_001)->assertJsonValidationErrors('amount');
        $this->reverse($paymentId, 4_000)->assertCreated();
        $this->reverse($paymentId, 1)->assertJsonValidationErrors('amount');
        $this->reverse($paymentId, 0)->assertJsonValidationErrors('amount');
        $this->assertSame(2, PaymentReversal::count());
        $this->assertSame(10_000, Payment::find($paymentId)->reversed_total);

        $pending = $this->pay($this->billId, 'card', 1_000)->json('id');
        $this->reverse($pending, 1)->assertJsonValidationErrors('amount'); // pending money cannot be reversed

        // The database refuses over-reversal even past the application.
        $this->expectException(QueryException::class);
        DB::table('payments')->where('id', $paymentId)->update(['reversed_total' => 10_001]);
    }

    public function test_a_settled_bill_needs_an_amendment_before_its_payments_are_reversed(): void
    {
        $paymentId = $this->pay($this->billId, 'cash', 14_850)->json('id');
        $this->reverse($paymentId, 100)->assertStatus(409)->assertJsonPath('code', 'reverse_needs_amendment');
        $this->assertSame(0, Payment::find($paymentId)->reversed_total);
    }

    public function test_cash_reversal_needs_an_open_drawer_and_the_permission(): void
    {
        $paymentId = $this->pay($this->billId, 'cash', 5_000)->json('id');

        $this->actingAs($this->cashier)->reverse($paymentId, 100)->assertForbidden();
        $noShift = $this->userWith(['payments.reverse', 'orders.view_all'], 'Reverser');
        $this->actingAs($noShift)->reverse($paymentId, 100)->assertStatus(409)->assertJsonPath('code', 'no_open_shift');
        $this->assertSame(0, PaymentReversal::count());
    }

    public function test_a_failure_part_way_through_a_reversal_leaves_nothing_behind(): void
    {
        $paymentId = $this->pay($this->billId, 'cash', 5_000)->json('id');
        $uuid = (string) Str::uuid();
        $fail = true;
        AuditLog::creating(function (AuditLog $log) use (&$fail) {
            if ($fail && $log->action === 'payment.reversed') {
                throw new RuntimeException('disk full'); // the very last write of the transaction
            }
        });

        $this->reverse($paymentId, 2_000, ['client_uuid' => $uuid])->assertStatus(500);
        $this->assertSame(0, PaymentReversal::count());
        $this->assertSame(0, Payment::find($paymentId)->reversed_total);
        $this->assertSame(0, Bill::find($this->billId)->reversed_total);
        $this->getJson('/api/shifts/current')->assertJsonPath('shift.expected_cash', 10_000, 'drawer untouched');

        // The same request, retried once the fault is gone, succeeds exactly once.
        $fail = false;
        $this->reverse($paymentId, 2_000, ['client_uuid' => $uuid])->assertCreated();
        $this->assertSame(2_000, Payment::find($paymentId)->reversed_total);
        $this->getJson('/api/shifts/current')->assertJsonPath('shift.expected_cash', 8_000);
    }

    public function test_reversal_records_are_permanent(): void
    {
        $paymentId = $this->pay($this->billId, 'cash', 5_000)->json('id');
        $reversal = PaymentReversal::find($this->reverse($paymentId, 1_000)->json('id'));

        foreach ([fn () => $reversal->update(['amount' => 1]), fn () => $reversal->delete(), fn () => Payment::find($paymentId)->update(['reversed_total' => 0])] as $attempt) {
            try {
                $attempt();
                $this->fail('A reversal was changed.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(1_000, Payment::find($paymentId)->reversed_total);
    }
}
