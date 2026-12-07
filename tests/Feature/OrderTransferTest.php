<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderTransfer;
use App\Models\Payment;
use App\Models\PrintJob;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Stock\RecipeService;
use App\Services\Stock\StockLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Moving an order to a free table: refused when the table is occupied (never merged), history kept, nothing re-sent. */
class OrderTransferTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private User $mover;

    private DiningTable $t3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->t3 = DiningTable::create(['name' => 'T3', 'area' => 'Inside']);
        $this->mover = $this->userWith(['tables.view_all', 'orders.view_all', 'orders.transfer', 'orders.create'], 'Head waiter');
    }

    private function move(int $orderId, DiningTable $to, array $extra = []): TestResponse
    {
        return $this->postJson("/api/orders/{$orderId}/transfer", ['table_id' => $to->id, 'reason' => 'Customers moved inside', 'client_uuid' => (string) Str::uuid(), ...$extra]);
    }

    public function test_an_order_moves_to_a_free_table_with_everything_it_had(): void
    {
        $orderId = $this->sentOrder(); // T1: 2 Brochette + 3 Primus + 1 Cake, sent
        $lines = OrderItem::where('order_id', $orderId)->orderBy('id')->get(['id', 'qty', 'unit_price', 'status', 'send_batch_id'])->toArray();
        $jobs = PrintJob::count();
        $audit = AuditLog::count();

        $res = $this->actingAs($this->mover)->move($orderId, $this->t3)->assertOk();

        $res->assertJsonPath('table.name', 'T3')->assertJsonPath('transfers.0.from', 'T1')->assertJsonPath('transfers.0.to', 'T3')
            ->assertJsonPath('transfers.0.reason', 'Customers moved inside')->assertJsonPath('transfers.0.by', $this->mover->name);
        $order = Order::findOrFail($orderId);
        $this->assertSame([$this->t3->id, 'open', $this->waiterUser->id], [$order->dining_table_id, $order->status, $order->waiter_id], 'the waiter stays the same');
        $this->assertSame(['free', 'occupied'], [$this->t1->fresh()->status, $this->t3->fresh()->status]);
        $this->assertSame($lines, OrderItem::where('order_id', $orderId)->orderBy('id')->get(['id', 'qty', 'unit_price', 'status', 'send_batch_id'])->toArray(), 'items, prices and sends untouched');
        $this->assertSame($jobs, PrintJob::count(), 'no ticket is printed again');
        $this->assertGreaterThan($audit, AuditLog::count(), 'earlier audit rows are kept and one is added');

        $transfer = OrderTransfer::sole();
        $this->assertSame([$this->t1->id, $this->t3->id, $this->mover->id, 'Customers moved inside'], [$transfer->from_table_id, $transfer->to_table_id, $transfer->user_id, $transfer->reason]);
        $log = AuditLog::where('action', 'order.transferred')->sole();
        $this->assertSame(['T1', 'T3'], [$log->before['table'], $log->after['table']]);

        // The old table is free for new guests; the moved order keeps working on its new table.
        $this->actingAs($this->waiterUser);
        $this->assertNotSame($orderId, $this->openOrder($this->waiterUser, $this->t1));
        $this->actingAs($this->mover)->addLine($orderId, $this->primus, 1)->assertSuccessful();
    }

    public function test_an_occupied_table_is_refused_and_nothing_is_merged(): void
    {
        $first = $this->sentOrder(); // T1
        $this->assign($this->waiterUser, $this->t2);
        $second = $this->openOrder($this->waiterUser, $this->t2);
        $this->addLine($second, $this->cake, 1);

        $this->actingAs($this->mover)->move($first, $this->t2)->assertStatus(409)->assertJsonPath('code', 'transfer_table_busy')
            ->assertJsonPath('message', 'Table T2 already has an open order. Choose a free table: orders are never merged.');

        $this->assertSame([$this->t1->id, $this->t2->id], [Order::find($first)->dining_table_id, Order::find($second)->dining_table_id]);
        $this->assertSame(1, OrderItem::where('order_id', $second)->count(), 'no items moved into the other order');
        $this->assertSame(0, OrderTransfer::count());
        $this->move($first, $this->t1)->assertStatus(409)->assertJsonPath('code', 'transfer_same_table');
    }

    public function test_a_billed_order_keeps_its_bill_and_payments_and_a_paid_order_cannot_move(): void
    {
        $orderId = $this->sentOrder();
        $billId = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0.id');
        $this->openShift($this->cashier);
        $this->pay($billId, 'cash', 5_000)->assertCreated();

        $this->actingAs($this->mover)->move($orderId, $this->t3)->assertOk();
        $this->assertSame(['billed', 'billed', 'free'], [Order::find($orderId)->status, $this->t3->fresh()->status, $this->t1->fresh()->status]);
        $this->assertSame([5_000, 14_850], [(int) Payment::where('bill_id', $billId)->sum('amount'), Bill::find($billId)->total]);

        $this->actingAs($this->cashier)->pay($billId, 'cash', 9_850)->assertCreated();
        $this->assertSame('paid', Order::find($orderId)->status);
        $this->assertSame('free', $this->t3->fresh()->status, 'paying frees the new table');
        $this->actingAs($this->mover)->move($orderId, $this->t2)->assertStatus(409)->assertJsonPath('code', 'transfer_not_active');
    }

    public function test_permission_and_table_access_are_required(): void
    {
        $this->actingAs($this->waiterUser)->move($this->sentOrder(), $this->t3)->assertForbidden(); // no orders.transfer
        // A waiter allowed to move orders, who only sees the tables assigned to them, serves T2.
        $assignedOnly = $this->waiter(['orders.transfer'], $this->t2);
        $orderId = $this->openOrder($assignedOnly, $this->t2);
        $this->actingAs($assignedOnly)->move($orderId, $this->t3)->assertForbidden(); // T3 is not theirs
        $this->assign($assignedOnly, $this->t3);
        $this->actingAs($assignedOnly)->move($orderId, $this->t3)->assertOk();
        $this->assertSame(1, OrderTransfer::count());
        $this->actingAs($this->mover)->move($orderId, $this->t2)->assertOk(); // back to T2 (free again)

        $this->actingAs($this->mover);
        $this->move($orderId, $this->t3, ['reason' => ''])->assertJsonValidationErrors('reason');
        $this->move($orderId, $this->t3, ['table_id' => 999])->assertJsonValidationErrors('table_id');
        $this->t3->forceFill(['active' => false])->save();
        $this->move($orderId, $this->t3)->assertStatus(409)->assertJsonPath('code', 'table_inactive');
    }

    public function test_a_retried_request_moves_once_and_the_database_refuses_two_orders_on_one_table(): void
    {
        $orderId = $this->sentOrder();
        $uuid = (string) Str::uuid();
        $this->actingAs($this->mover)->move($orderId, $this->t3, ['client_uuid' => $uuid])->assertOk();
        $this->move($orderId, $this->t3, ['client_uuid' => $uuid])->assertOk();
        $this->assertSame(1, OrderTransfer::count());
        $this->move($orderId, $this->t2, ['client_uuid' => $uuid])->assertStatus(409)->assertJsonPath('code', 'duplicate_request');

        // Two moves racing to the same table: whatever the code does, the one-active-order-per-table index refuses.
        $other = $this->openOrder($this->waiterUser, $this->t1);
        $this->expectException(UniqueConstraintViolationException::class);
        Order::whereKey($other)->update(['dining_table_id' => $this->t3->id]);
    }

    public function test_stock_is_not_deducted_again_and_offline_work_on_the_moved_order_still_applies(): void
    {
        $owner = $this->owner();
        $beef = StockItem::create(['name' => 'Beef', 'unit' => 'kg', 'created_by' => $owner->id]);
        app(StockLedger::class)->record($owner, $beef, ['type' => 'opening', 'quantity' => '5', 'unit' => 'kg', 'client_uuid' => (string) Str::uuid()]);
        app(RecipeService::class)->save($owner, $this->brochette, [['stock_item_id' => $beef->id, 'quantity' => '200', 'unit' => 'g']]);
        $orderId = $this->sentOrder();
        $movements = StockMovement::count();

        $this->actingAs($this->mover)->move($orderId, $this->t3)->assertOk();
        $this->assertSame($movements, StockMovement::count(), 'moving a table never touches stock');
        $this->assertSame('4600.000', $beef->fresh()->balance);

        // The venue agent refers to orders by id, never by table: the moved order still takes its offline work.
        $this->actingAs($this->waiterUser)->getJson("/api/orders/{$orderId}")->assertOk()->assertJsonPath('table.name', 'T3');
    }
}
