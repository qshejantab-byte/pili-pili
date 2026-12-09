<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemVoid;
use App\Models\PrintJob;
use App\Models\SendBatch;
use App\Models\User;
use App\Support\BusinessDay;
use App\Support\Qty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Void review (owner decision, 2026-12-09): a void takes effect at once, then a second person approves or rejects it.
 * The standard order is 2 Brochette (3 500) + 3 Primus (1 500) + 1 Cake (2 000) = 13 500.
 */
class VoidReviewTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private int $orderId;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->reviewer = $this->userWith(['voids.approve', 'backoffice.access', 'reports.voids', 'reports.dayclose', 'dayclose.approve'], 'Reviewer');
        $this->orderId = $this->sentOrder();
    }

    private function line(string $name): OrderItem
    {
        return OrderItem::where('order_id', $this->orderId)->where('item_name', $name)->where('status', 'sent')->orderBy('id')->firstOrFail();
    }

    private function voidOne(string $name, array $extra = []): OrderItemVoid
    {
        $this->actingAs($this->supervisor)->voidLine($this->orderId, $this->line($name)->id, 1, $extra)->assertCreated();

        return OrderItemVoid::latest('id')->firstOrFail();
    }

    public function test_a_void_takes_effect_at_once_and_waits_for_a_second_person(): void
    {
        $void = $this->voidOne('Cake');

        $this->assertSame('pending', $void->review_status);
        $this->assertSame(1, $this->line('Cake')->voided_qty, 'the void already took effect');
        $list = $this->actingAs($this->reviewer)->getJson('/api/voids/review')->assertOk();
        $list->assertJsonPath('pending.0.voided_by', $this->supervisor->name)->assertJsonPath('pending.0.item_name', 'Cake')
            ->assertJsonPath('pending.0.amount', 2_000)->assertJsonPath('pending.0.recoverable', true);
        $this->getJson('/api/voids/review/summary')->assertExactJson(['pending' => 1]);

        $this->postJson("/api/voids/{$void->id}/approve", ['note' => 'Seen with the guest'])->assertOk()
            ->assertJsonPath('review_status', 'approved')->assertJsonPath('reviewed_by', $this->reviewer->name);
        $this->assertSame([$this->reviewer->id, 'Seen with the guest'], [$void->fresh()->reviewed_by, $void->fresh()->review_note]);
        $this->assertSame('approved', AuditLog::where('action', 'void.approved')->sole()->after['review_status']);

        // A second click, or another reviewer at the same time, changes nothing.
        $this->postJson("/api/voids/{$void->id}/reject", ['reason' => 'Too late'])->assertStatus(409)->assertJsonPath('code', 'void_already_reviewed');
        $this->getJson('/api/voids/review/summary')->assertExactJson(['pending' => 0]);
    }

    public function test_nobody_reviews_their_own_void_and_the_owner_is_approved_automatically(): void
    {
        $both = $this->userWith(['orders.void_sent', 'orders.view_all', 'tables.view_all', 'voids.approve'], 'Manager');
        $this->actingAs($both)->voidLine($this->orderId, $this->line('Cake')->id, 1)->assertCreated();
        $own = OrderItemVoid::sole();
        $this->getJson('/api/voids/review')->assertJsonPath('pending.0.own', true);
        $this->postJson("/api/voids/{$own->id}/approve")->assertStatus(409)->assertJsonPath('code', 'void_own');
        $this->postJson("/api/voids/{$own->id}/reject", ['reason' => 'Nope'])->assertStatus(409);

        $owner = $this->owner();
        $this->actingAs($owner)->voidLine($this->orderId, $this->line('Primus')->id, 1, ['disposition' => 'waste'])->assertCreated();
        $auto = OrderItemVoid::latest('id')->first();
        $this->assertSame(['approved', $owner->id], [$auto->review_status, $auto->reviewed_by]);
        $this->getJson('/api/voids/review')->assertJsonPath('decided.0.automatic', true);

        // The Owner reviews the manager's void.
        $this->postJson("/api/voids/{$own->id}/approve")->assertOk();
    }

    public function test_reviewing_needs_the_permission(): void
    {
        $void = $this->voidOne('Cake');
        foreach ([$this->waiterUser, $this->supervisor, $this->manager] as $user) {
            $this->actingAs($user)->getJson('/api/voids/review')->assertForbidden();
            $this->postJson("/api/voids/{$void->id}/approve")->assertForbidden();
        }
        $this->actingAs($this->reviewer)->postJson("/api/voids/{$void->id}/reject", ['reason' => 'x'])->assertJsonValidationErrors('reason');
        $this->assertSame('pending', $void->fresh()->review_status);
    }

    public function test_a_rejected_void_puts_the_item_back_on_the_open_order_without_printing(): void
    {
        $void = $this->voidOne('Brochette');
        $jobs = PrintJob::count();

        $this->actingAs($this->reviewer)->postJson("/api/voids/{$void->id}/reject", ['reason' => 'The guest ate it'])->assertOk()
            ->assertJsonPath('review_status', 'rejected')->assertJsonPath('reinstated', true);

        $back = OrderItem::find($void->fresh()->reinstated_item_id);
        $this->assertSame(['Brochette', 1, 3_500, 'sent', $this->reviewer->id], [$back->item_name, $back->qty, $back->unit_price, $back->status, $back->added_by]);
        $this->assertSame($jobs, PrintJob::count(), 'the kitchen is not asked to make it again');
        $this->assertSame('Void rejected: The guest ate it', SendBatch::find($back->send_batch_id)->note);
        $this->assertSame(1, $this->line('Brochette')->voided_qty, 'the void itself stays in the history');
        $this->assertTrue(AuditLog::where('action', 'void.rejected')->sole()->after['recovered']);

        // It is charged like any item: 13 500 again.
        $this->actingAs($this->waiterUser)->billOrder($this->orderId)->assertJsonPath('bills.0.subtotal', 13_500);
    }

    public function test_a_rejection_on_a_billed_order_reopens_it_and_the_next_bill_charges_the_item(): void
    {
        $this->actingAs($this->waiterUser)->billOrder($this->orderId)->assertCreated();
        $void = $this->voidOne('Cake'); // the open bill is reissued without it
        $this->assertSame(11_500, $this->activeBill($this->orderId)->subtotal);
        $this->assertSame('billed', Order::find($this->orderId)->status);

        $this->actingAs($this->reviewer)->postJson("/api/voids/{$void->id}/reject", ['reason' => 'Not allowed'])->assertOk();

        $this->assertSame('open', Order::find($this->orderId)->status, 'billed orders reopen, like when items are added');
        $this->actingAs($this->waiterUser)->billOrder($this->orderId)->assertSuccessful();
        $this->assertSame(13_500, $this->activeBill($this->orderId)->subtotal);
    }

    public function test_a_rejection_takes_back_stock_that_was_returned_and_leaves_wasted_stock_alone(): void
    {
        $boss = $this->owner();
        $fanta = Item::findOrFail($this->actingAs($boss)->postJson('/api/items', [
            'category_id' => $this->primus->category_id, 'department_id' => $this->primus->department_id,
            'name' => 'Fanta', 'base_price' => 800, 'stock' => ['track' => true, 'unit' => 'bottle', 'quantity' => '24'],
        ])->json('id'));
        $balance = fn () => Qty::format($fanta->fresh()->stockItem->balanceMilli(), 'bottle');
        $orderId = $this->openOrder($boss, $this->t2);
        $this->addLine($orderId, $fanta, 3)->assertSuccessful(); // one stays, so the order stays open
        $this->send($orderId)->assertCreated();
        $line = OrderItem::where('order_id', $orderId)->where('item_id', $fanta->id)->sole();

        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 1)->assertCreated(); // back to stock
        $returned = OrderItemVoid::latest('id')->first();
        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 1, ['disposition' => 'waste'])->assertCreated();
        $wasted = OrderItemVoid::latest('id')->first();
        $this->assertSame('22', $balance());

        $this->actingAs($this->reviewer)->postJson("/api/voids/{$returned->id}/reject", ['reason' => 'It was served'])->assertOk();
        $this->assertSame('21', $balance(), 'the bottle put back on the shelf leaves it again');
        $this->postJson("/api/voids/{$wasted->id}/reject", ['reason' => 'It was served'])->assertOk();
        $this->assertSame('21', $balance(), 'a wasted bottle had already left the stock');
        $this->assertSame(3, OrderItem::where('order_id', $orderId)->where('item_id', $fanta->id)->count(), 'the line and both bottles put back');
    }

    public function test_when_every_item_was_voided_the_order_closed_and_a_rejection_is_not_recovered(): void
    {
        $order = Order::findOrFail($this->orderId);
        foreach (OrderItem::where('order_id', $order->id)->get() as $line) {
            $this->actingAs($this->supervisor)->voidLine($order->id, $line->id, $line->qty)->assertCreated();
        }
        $this->assertSame('void', $order->fresh()->status);

        $void = OrderItemVoid::firstOrFail();
        $this->actingAs($this->reviewer)->postJson("/api/voids/{$void->id}/reject", ['reason' => 'Table never left'])
            ->assertOk()->assertJsonPath('reinstated', false);
        $this->assertSame('void', $order->fresh()->status, 'the table may already have new guests');
    }

    public function test_a_rejection_after_payment_is_recorded_as_not_recovered(): void
    {
        $void = $this->voidOne('Cake');
        $this->actingAs($this->waiterUser)->billOrder($this->orderId)->assertCreated();
        $bill = $this->activeBill($this->orderId);
        $this->openShift($this->cashier);
        $this->actingAs($this->cashier)->pay($bill->id, 'cash', $bill->total, ['tendered' => $bill->total])->assertSuccessful();
        $this->assertSame('paid', Order::find($this->orderId)->status);

        $this->actingAs($this->reviewer)->getJson('/api/voids/review')->assertJsonPath('pending.0.recoverable', false);
        $this->postJson("/api/voids/{$void->id}/reject", ['reason' => 'Guest had already left'])->assertOk()->assertJsonPath('reinstated', false);

        $this->assertNull($void->fresh()->reinstated_item_id);
        $this->assertSame('paid', Order::find($this->orderId)->status, 'a paid order is never reopened');
        $this->assertFalse(AuditLog::where('action', 'void.rejected')->sole()->after['recovered']);
        $today = BusinessDay::today();
        $row = $this->getJson("/api/reports/voids?from={$today}&to={$today}")->json('tables.0.rows.0');
        $this->assertSame(['rejected_lost', $this->reviewer->name, $this->supervisor->name], [$row['review'], $row['reviewed_by'], $row['by']]);
    }

    public function test_the_day_cannot_close_while_a_void_waits_for_review(): void
    {
        $void = $this->voidOne('Cake');
        $date = BusinessDay::today();
        $this->actingAs($this->reviewer);
        $report = $this->getJson('/api/day-close?date='.$date)->json('report');
        $this->assertContains('voids_to_review', $report['blockers']);
        $this->assertSame(1, $report['voids']['to_review']);

        $this->postJson("/api/voids/{$void->id}/approve")->assertOk();
        $this->assertNotContains('voids_to_review', $this->getJson('/api/day-close?date='.$date)->json('report.blockers'));
    }

    public function test_a_void_record_is_reviewed_only_once_and_otherwise_never_changes(): void
    {
        $void = $this->voidOne('Cake');
        $void->forceFill(['review_status' => 'approved', 'reviewed_by' => $this->reviewer->id, 'reviewed_at' => now()])->save();
        foreach ([['review_status' => 'rejected'], ['qty' => 2], ['reason' => 'Other']] as $change) {
            try {
                $void->fresh()->forceFill($change)->save();
                $this->fail('A reviewed void was changed: '.json_encode($change));
            } catch (LogicException) {
            }
        }
        $this->assertSame('approved', $void->fresh()->review_status);
    }
}
