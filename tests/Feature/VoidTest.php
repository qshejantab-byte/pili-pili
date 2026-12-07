<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\PrintJob;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Phase 5: voids of sent items. The standard order is 2 Brochette + 3 Primus + 1 Cake = 13 500 (+10 % = 14 850). */
class VoidTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->orderId = $this->sentOrder();
    }

    private function line(string $name): OrderItem
    {
        return OrderItem::where('order_id', $this->orderId)->where('item_name', $name)->sole();
    }

    public function test_a_partial_void_keeps_the_sent_line_and_records_everything(): void
    {
        $line = $this->line('Brochette');

        $this->actingAs($this->supervisor)->voidLine($this->orderId, $line->id, 1, ['note' => 'Too slow', 'disposition' => 'waste'])->assertCreated();

        $line->refresh();
        $this->assertSame([2, 1, 1], [$line->qty, $line->voided_qty, $line->activeQty()], 'the sent line keeps its quantity');
        $void = OrderItemVoid::sole();
        // Brochette has no counted stock: "wasted" is not recorded for it (nothing moves in the stock).
        $this->assertSame(['Brochette', 1, 3_500, 3_500, 'Customer changed mind', 'Too slow', null, $this->supervisor->id, $this->kitchen->id],
            [$void->item_name, $void->qty, $void->unit_price, $void->amount, $void->reason, $void->note, $void->disposition, $void->voided_by, $void->department_id]);
        $log = AuditLog::where('action', 'order_item.voided_sent')->sole();
        $this->assertEquals(['voided_qty' => 0, 'active_qty' => 2], $log->before);
        $this->assertSame(1, $log->after['voided_qty']);

        // The kitchen ticket was still waiting with other units on it: a CANCEL ticket goes to the kitchen printer.
        $cancel = PrintJob::find($void->print_job_id);
        $this->assertSame(['void', $this->kitchenPrinter->id], [$cancel->payload['type'], $cancel->printer_id]);
        $this->assertSame([['qty' => 1, 'name' => 'Brochette']], $cancel->payload['lines']);

        // The bill only charges what stands.
        $this->actingAs($this->waiterUser)->billOrder($this->orderId)->assertJsonPath('bills.0.subtotal', 10_000);
    }

    public function test_voiding_everything_on_an_unprinted_ticket_cancels_that_ticket_instead(): void
    {
        $cakeJob = PrintJob::where('kind', 'order')->where('printer_id', $this->kitchenPrinter->id)->sole();
        $this->actingAs($this->supervisor);
        $this->voidLine($this->orderId, $this->line('Brochette')->id, 2)->assertCreated();
        $this->voidLine($this->orderId, $this->line('Cake')->id, 1)->assertCreated();

        $this->assertSame('cancelled', $cakeJob->fresh()->status);
        $this->assertNull(OrderItemVoid::latest('id')->first()->print_job_id);
    }

    public function test_the_same_units_can_never_be_voided_twice(): void
    {
        $line = $this->line('Primus');
        $uuid = (string) Str::uuid();
        $this->actingAs($this->supervisor);

        $this->voidLine($this->orderId, $line->id, 2, ['client_uuid' => $uuid])->assertCreated();
        $this->voidLine($this->orderId, $line->id, 2, ['client_uuid' => $uuid])->assertOk()->assertJsonPath('replayed', true);
        $this->voidLine($this->orderId, $line->id, 2)->assertJsonValidationErrors('qty'); // only 1 left
        $this->voidLine($this->orderId, $line->id, 1)->assertCreated();
        $this->voidLine($this->orderId, $line->id, 1)->assertJsonValidationErrors('qty'); // none left
        $this->assertSame(3, (int) OrderItemVoid::sum('qty'));

        // The database refuses it even if the application did not.
        $this->expectException(QueryException::class);
        DB::table('order_items')->where('id', $line->id)->update(['voided_qty' => 4]);
    }

    public function test_the_sent_line_itself_is_immutable(): void
    {
        $line = $this->line('Primus');
        foreach ([fn () => $line->update(['qty' => 1]), fn () => $line->update(['voided_qty' => 9]), fn () => $line->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A sent line was changed.');
            } catch (LogicException) {
            }
        }
        $this->expectException(LogicException::class);
        OrderItemVoid::create([
            'order_item_id' => $line->id, 'order_id' => $this->orderId, 'department_id' => $line->department_id, 'item_name' => 'x', 'qty' => 1,
            'unit_price' => 1, 'amount' => 1, 'void_reason_id' => $this->spilled->id, 'reason' => 'x', 'disposition' => 'waste',
            'voided_by' => $this->supervisor->id, 'business_date' => now()->toDateString(), 'client_uuid' => (string) Str::uuid(), 'created_at' => now(),
        ])->delete();
    }

    public function test_a_reason_and_a_stock_choice_are_required(): void
    {
        $line = $this->line('Cake');
        $this->actingAs($this->supervisor);
        $this->voidLine($this->orderId, $line->id, 1, ['void_reason_id' => 999_999])->assertJsonValidationErrors('void_reason_id');
        $this->spilled->update(['active' => false]);
        $this->voidLine($this->orderId, $line->id, 1, ['void_reason_id' => $this->spilled->id])->assertJsonValidationErrors('void_reason_id');
        $this->voidLine($this->orderId, $line->id, 1, ['disposition' => 'eaten'])->assertJsonValidationErrors('disposition');
        $this->postJson("/api/orders/{$this->orderId}/items/{$line->id}/void", ['client_uuid' => (string) Str::uuid(), 'qty' => 1])
            ->assertJsonValidationErrors(['void_reason_id']);
        $this->voidLine($this->orderId, $line->id, 1, ['void_reason_id' => null, 'reason_text' => 'ok'])->assertJsonValidationErrors('reason_text');
        $this->assertSame(0, OrderItemVoid::count());
    }

    public function test_a_staff_member_can_type_the_reason_when_none_in_the_list_fits(): void
    {
        $line = $this->line('Cake');
        $this->actingAs($this->supervisor)->voidLine($this->orderId, $line->id, 1, ['void_reason_id' => null, 'reason_text' => ' Dropped by the guest ', 'disposition' => null])->assertCreated();

        $void = OrderItemVoid::sole();
        $this->assertSame([null, 'Dropped by the guest', null], [$void->void_reason_id, $void->reason, $void->disposition]);
        $this->assertSame('Dropped by the guest', PrintJob::find($void->print_job_id)->payload['reason'], 'the CANCEL ticket says why');
        $log = AuditLog::where('action', 'order_item.voided_sent')->sole();
        $this->assertTrue($log->after['typed_reason']);
    }

    public function test_voiding_sent_items_needs_the_permission_and_access_to_the_table(): void
    {
        $line = $this->line('Cake');
        $this->actingAs($this->waiterUser)->voidLine($this->orderId, $line->id, 1)->assertForbidden(); // can void drafts, not sent items
        $otherWaiter = $this->waiter(['orders.void_sent'], $this->t2);
        $this->actingAs($otherWaiter)->voidLine($this->orderId, $line->id, 1)->assertForbidden();
        $this->assertSame(0, OrderItemVoid::count());
        $this->assertSame(2, AuditLog::where('action', 'access.denied')->count());
    }

    public function test_voiding_units_on_an_unpaid_bill_makes_a_new_version_without_them(): void
    {
        $bill = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0');

        $this->actingAs($this->supervisor)->voidLine($this->orderId, $this->line('Primus')->id, 1)->assertCreated();

        $v2 = Bill::where('order_id', $this->orderId)->where('status', 'open')->sole();
        $this->assertSame([$bill['number'], 2, 12_000, 13_200], [$v2->number, $v2->version, $v2->subtotal, $v2->total]);
        $this->assertSame('superseded', Bill::find($bill['id'])->status);
        $this->assertSame('billed', Order::find($this->orderId)->status);
    }

    public function test_voiding_after_a_partial_payment_credits_what_was_paid(): void
    {
        $bill = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0');
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 14_000)->assertCreated();

        // A 3 500 Brochette is voided: the new total 11 000 is less than the 14 000 already paid.
        $this->actingAs($this->supervisor)->voidLine($this->orderId, $this->line('Brochette')->id, 1)->assertCreated();
        $data = $this->getJson("/api/orders/{$this->orderId}/billing")->json();
        $v2 = collect($data['bills'])->firstWhere('status', 'open');
        $this->assertSame([11_000, 14_000, 0, 3_000], [$v2['total'], $v2['net_paid'], $v2['balance'], $v2['refund_due']]);
        $this->assertSame('billed', Order::find($this->orderId)->status, 'not settled while money must go back');

        // The supervisor gives 3 000 back from their drawer; the bill is then settled.
        $this->openShift($this->supervisor);
        $paymentId = $v2['reversible_payments'][0]['id'];
        $this->actingAs($this->supervisor)->reverse($paymentId, 3_000, ['reason' => 'Brochette returned'])->assertCreated();

        $this->assertSame('paid', Bill::find($v2['id'])->status);
        $this->assertSame('paid', Order::find($this->orderId)->status);
        $this->assertSame('free', DiningTable::find($this->t1->id)->status);
    }

    public function test_a_failure_part_way_through_a_void_leaves_nothing_behind(): void
    {
        $bill = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0');
        $jobs = PrintJob::count();
        AuditLog::creating(function (AuditLog $log) {
            if ($log->action === 'order_item.voided_sent') {
                throw new RuntimeException('disk full');
            }
        });

        $this->actingAs($this->supervisor)->voidLine($this->orderId, $this->line('Primus')->id, 2)->assertStatus(500);
        $this->assertSame(0, OrderItemVoid::count());
        $this->assertSame(0, $this->line('Primus')->voided_qty);
        $this->assertSame($jobs, PrintJob::count(), 'no cancel ticket');
        $this->assertSame([$bill['id']], Bill::where('order_id', $this->orderId)->pluck('id')->all(), 'no new bill version');
        $this->assertSame('open', Bill::find($bill['id'])->status);
    }

    public function test_units_on_a_paid_bill_need_an_amendment(): void
    {
        $bill = $this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0');
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 14_850)->assertCreated();

        $this->actingAs($this->supervisor)->voidLine($this->orderId, $this->line('Cake')->id, 1)
            ->assertStatus(409)->assertJsonPath('code', 'void_needs_amendment');
        $this->assertSame(0, OrderItemVoid::count());
        $this->assertSame(0, $this->line('Cake')->voided_qty, 'rolled back');
    }

    public function test_voiding_every_sent_unit_of_an_unbilled_order_cancels_it_and_frees_the_table(): void
    {
        $this->actingAs($this->supervisor);
        foreach (['Brochette' => 2, 'Primus' => 3, 'Cake' => 1] as $name => $qty) {
            $this->voidLine($this->orderId, $this->line($name)->id, $qty)->assertCreated();
        }
        $this->assertSame('void', Order::find($this->orderId)->status);
        $this->assertSame('free', DiningTable::find($this->t1->id)->status);
        $this->assertSame(13_500, (int) OrderItemVoid::sum('amount'));
    }

    public function test_drafts_are_still_removed_the_phase_2_way(): void
    {
        $this->actingAs($this->waiterUser)->addLine($this->orderId, $this->isombe);
        $draft = OrderItem::where('status', 'draft')->sole();
        $this->postJson("/api/orders/{$this->orderId}/items/{$draft->id}/void", [])->assertForbidden(); // no void_sent
        $this->actingAs($this->supervisor)->voidLine($this->orderId, $draft->id, 1)->assertStatus(409)->assertJsonPath('code', 'line_not_sent');
    }
}
