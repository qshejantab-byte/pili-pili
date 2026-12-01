<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/** Phase 2, steps 2–3: opening a table, draft lines, price snapshots, access and duplicate requests. */
class OrderEntryTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
    }

    public function test_waiter_opens_an_assigned_table_and_gets_a_numbered_order(): void
    {
        $alice = $this->waiter([], $this->t1);
        $this->assign($alice, $this->t2);

        $first = $this->actingAs($alice)->postJson("/api/tables/{$this->t1->id}/order")->assertCreated()
            ->assertJsonPath('number', 1)->assertJsonPath('status', 'open')->assertJsonPath('table.name', 'T1')
            ->assertJsonPath('waiter.id', $alice->id)->json('id');
        $this->postJson("/api/tables/{$this->t2->id}/order")->assertCreated()->assertJsonPath('number', 2);

        // Opening an open table again returns its order (two devices, or a double tap).
        $this->postJson("/api/tables/{$this->t1->id}/order")->assertOk()->assertJsonPath('id', $first);
        $this->assertSame('occupied', $this->t1->fresh()->status);
        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(2, AuditLog::where('action', 'order.opened')->count());
    }

    public function test_a_waiter_cannot_open_or_touch_someone_elses_table(): void
    {
        $alice = $this->waiter([], $this->t1);
        $bob = $this->waiter(['orders.reprint'], $this->t2);
        $orderId = $this->openOrder($alice, $this->t1);

        $this->actingAs($bob)->postJson("/api/tables/{$this->t1->id}/order")->assertForbidden();
        $this->getJson("/api/orders/{$orderId}")->assertForbidden();
        $this->addLine($orderId, $this->brochette)->assertForbidden();
        $this->send($orderId)->assertForbidden();
        $this->postJson("/api/orders/{$orderId}/cancel")->assertForbidden();
        $this->assertDatabaseCount('order_items', 0);
        $this->assertNotNull(AuditLog::where('action', 'access.denied')->where('user_id', $bob->id)->first());

        // Seeing every order does not allow changing it.
        $auditor = $this->userWith(['orders.view_all', 'orders.create'], 'Supervisor');
        $this->actingAs($auditor)->getJson("/api/orders/{$orderId}")->assertOk();
        $this->addLine($orderId, $this->brochette)->assertForbidden();
    }

    public function test_every_order_action_requires_its_permission(): void
    {
        $owner = $this->owner();
        $orderId = $this->openOrder($owner, $this->t1);
        $lineId = $this->addLine($orderId, $this->brochette)->json('lines.0.id');
        $batchId = $this->send($orderId)->json('batch_id');
        $draftId = $this->addLine($orderId, $this->isombe)->json('lines.1.id');

        $nobody = $this->userWith(['tables.view_all'], 'Viewer');
        $this->actingAs($nobody);
        $this->postJson("/api/tables/{$this->t2->id}/order")->assertForbidden();
        $this->addLine($orderId, $this->brochette)->assertForbidden();
        $this->patchJson("/api/orders/{$orderId}/items/{$draftId}", ['qty' => 3])->assertForbidden();
        $this->deleteJson("/api/orders/{$orderId}/items/{$draftId}")->assertForbidden();
        $this->send($orderId)->assertForbidden();
        $this->postJson("/api/orders/{$orderId}/batches/{$batchId}/reprint")->assertForbidden();
        $this->postJson("/api/orders/{$orderId}/cancel")->assertForbidden();
        $this->getJson('/api/pos/menu')->assertForbidden();
        $this->getJson('/api/print-jobs')->assertForbidden();

        $this->actingAs($this->userWith([], 'Nothing'))->getJson("/api/orders/{$orderId}")->assertForbidden();
        $this->assertSame(1, OrderItem::where('status', 'sent')->count());
        $this->assertSame(1, OrderItem::where('status', 'draft')->count());
        $this->assertSame($lineId, OrderItem::where('status', 'sent')->value('id'));
    }

    public function test_lines_snapshot_name_department_and_price(): void
    {
        $alice = $this->waiter([], $this->t1);
        $orderId = $this->openOrder($alice, $this->t1);

        $this->addLine($orderId, $this->brochette, 2, ['note' => '  no chilli  '])->assertOk()
            ->assertJsonPath('lines.0.item_name', 'Brochette')
            ->assertJsonPath('lines.0.unit_price', 3500)
            ->assertJsonPath('lines.0.note', 'no chilli')
            ->assertJsonPath('lines.0.status', 'draft')
            ->assertJsonPath('total', 7000)
            ->assertJsonPath('draft_count', 1);

        // Later menu changes never alter lines already taken.
        $this->brochette->update(['base_price' => 9999, 'name' => 'Renamed']);
        $this->getJson("/api/orders/{$orderId}")->assertJsonPath('lines.0.unit_price', 3500)->assertJsonPath('lines.0.item_name', 'Brochette');
        $this->addLine($orderId, $this->brochette)->assertJsonPath('lines.1.unit_price', 9999);
    }

    public function test_items_that_are_not_on_sale_are_refused(): void
    {
        $owner = $this->owner();
        $orderId = $this->openOrder($owner, $this->t1);

        $this->brochette->update(['active' => false]);
        $this->addLine($orderId, $this->brochette)->assertJsonValidationErrors('item_id');
        $this->cake->category->update(['active' => false]);
        $this->addLine($orderId, $this->cake)->assertJsonValidationErrors('item_id');
        $this->bar->update(['active' => false]);
        $this->addLine($orderId, $this->primus)->assertJsonValidationErrors('item_id');
        $this->isombe->category->menu->update(['active' => false]);
        $this->addLine($orderId, $this->isombe)->assertJsonValidationErrors('item_id');
        $this->postJson("/api/orders/{$orderId}/items", ['item_id' => 999999, 'qty' => 1, 'client_uuid' => (string) Str::uuid()])
            ->assertJsonValidationErrors('item_id');

        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_quantities_and_notes_are_validated(): void
    {
        $orderId = $this->openOrder($this->owner(), $this->t1);

        $this->addLine($orderId, $this->brochette, 0)->assertJsonValidationErrors('qty');
        $this->addLine($orderId, $this->brochette, 1000)->assertJsonValidationErrors('qty');
        $this->addLine($orderId, $this->brochette, 1, ['note' => str_repeat('x', 121)])->assertJsonValidationErrors('note');
        $this->postJson("/api/orders/{$orderId}/items", ['item_id' => $this->brochette->id, 'qty' => 1, 'client_uuid' => 'abc'])
            ->assertJsonValidationErrors('client_uuid');
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_a_repeated_add_request_is_recorded_once(): void
    {
        $owner = $this->owner();
        $orderId = $this->openOrder($owner, $this->t1);
        $uuid = (string) Str::uuid();
        $payload = ['item_id' => $this->primus->id, 'qty' => 2, 'client_uuid' => $uuid];

        $this->postJson("/api/orders/{$orderId}/items", $payload)->assertOk()->assertJsonCount(1, 'lines');
        $this->postJson("/api/orders/{$orderId}/items", $payload)->assertOk()->assertJsonCount(1, 'lines')->assertJsonPath('total', 3000);
        $this->assertSame(1, AuditLog::where('action', 'order_item.added')->count());

        // The same id on another order is a client bug, never a silent success.
        $other = $this->openOrder($owner, $this->t2);
        $this->postJson("/api/orders/{$other}/items", $payload)->assertStatus(409)->assertJsonPath('code', 'duplicate_request');
    }

    public function test_draft_lines_can_be_changed_and_removed_but_sent_lines_cannot(): void
    {
        $alice = $this->waiter([], $this->t1);
        $orderId = $this->openOrder($alice, $this->t1);
        $draft = $this->addLine($orderId, $this->brochette)->json('lines.0.id');

        $this->patchJson("/api/orders/{$orderId}/items/{$draft}", ['qty' => 3, 'note' => 'well done'])->assertOk()
            ->assertJsonPath('lines.0.qty', 3)->assertJsonPath('lines.0.note', 'well done')->assertJsonPath('total', 10500);
        $log = AuditLog::where('action', 'order_item.updated')->first();
        $this->assertSame(1, $log->before['qty']);
        $this->assertSame(3, $log->after['qty']);

        $this->send($orderId)->assertCreated();
        $this->patchJson("/api/orders/{$orderId}/items/{$draft}", ['qty' => 1])->assertStatus(409)->assertJsonPath('code', 'line_already_sent');
        $this->deleteJson("/api/orders/{$orderId}/items/{$draft}")->assertStatus(409)->assertJsonPath('code', 'line_already_sent');

        $second = $this->addLine($orderId, $this->isombe)->json('lines.1.id');
        $this->deleteJson("/api/orders/{$orderId}/items/{$second}")->assertOk()->assertJsonCount(1, 'lines')->assertJsonPath('total', 10500);
        $this->assertSame('void', OrderItem::find($second)->status);
        $this->assertSame($alice->id, OrderItem::find($second)->voided_by);
        $this->deleteJson("/api/orders/{$orderId}/items/{$second}")->assertStatus(409)->assertJsonPath('code', 'line_void');
    }

    public function test_a_line_from_another_order_is_not_found(): void
    {
        $owner = $this->owner();
        $a = $this->openOrder($owner, $this->t1);
        $b = $this->openOrder($owner, $this->t2);
        $lineOfB = $this->addLine($b, $this->brochette)->json('lines.0.id');

        $this->patchJson("/api/orders/{$a}/items/{$lineOfB}", ['qty' => 5])->assertNotFound();
        $this->deleteJson("/api/orders/{$a}/items/{$lineOfB}")->assertNotFound();
        $this->assertSame(1, OrderItem::find($lineOfB)->qty);
    }

    public function test_manual_price_needs_the_override_permission(): void
    {
        $alice = $this->waiter([], $this->t1);
        $orderId = $this->openOrder($alice, $this->t1);

        $this->addLine($orderId, $this->brochette, 1, ['unit_price' => 100])->assertForbidden();
        $this->addLine($orderId, $this->brochette, 1, ['unit_price' => 3500])->assertOk(); // same as the menu price
        $line = OrderItem::first();
        $this->patchJson("/api/orders/{$orderId}/items/{$line->id}", ['unit_price' => 100])->assertForbidden();
        $this->assertSame(3500, $line->fresh()->unit_price);
        $this->assertSame(2, AuditLog::where('action', 'access.denied')->where('user_id', $alice->id)->count());

        $boss = $this->waiter(['pricing.override'], $this->t2);
        $other = $this->openOrder($boss, $this->t2);
        $this->addLine($other, $this->brochette, 1, ['unit_price' => 3000])->assertOk()
            ->assertJsonPath('lines.0.unit_price', 3000)->assertJsonPath('lines.0.base_price', 3500)->assertJsonPath('lines.0.price_overridden', true);
    }

    public function test_an_order_with_nothing_sent_can_be_cancelled_and_frees_the_table(): void
    {
        $alice = $this->waiter([], $this->t1);
        $orderId = $this->openOrder($alice, $this->t1);
        $this->addLine($orderId, $this->brochette);

        $this->postJson("/api/orders/{$orderId}/cancel")->assertOk()->assertJsonPath('status', 'void')->assertJsonCount(0, 'lines');
        $this->assertSame('free', $this->t1->fresh()->status);
        $this->assertNotNull(AuditLog::where('action', 'order.cancelled')->first());

        // The table can be opened again; the cancelled order is now closed.
        $this->addLine($orderId, $this->brochette)->assertStatus(409)->assertJsonPath('code', 'order_not_open');
        $new = $this->openOrder($alice, $this->t1);
        $this->assertNotSame($orderId, $new);

        $this->addLine($new, $this->brochette);
        $this->send($new)->assertCreated();
        $this->postJson("/api/orders/{$new}/cancel")->assertStatus(409)->assertJsonPath('code', 'order_has_sent_items');
    }

    public function test_the_database_allows_one_active_order_per_table(): void
    {
        $owner = $this->owner();
        $this->openOrder($owner, $this->t1);

        $this->expectException(UniqueConstraintViolationException::class);
        Order::create([
            'business_date' => now()->toDateString(), 'number' => 99, 'dining_table_id' => $this->t1->id,
            'waiter_id' => $owner->id, 'opened_by' => $owner->id, 'status' => 'open', 'opened_at' => now(),
        ]);
    }

    public function test_order_numbers_restart_each_business_day(): void
    {
        // Phase 5: a business day starts at 05:00 Kigali (settings.day_starts_hour), not at midnight.
        Setting::current()->update(['idle_timeout_minutes' => 480]);
        $owner = $this->owner();
        $this->travelTo(now()->setTime(23, 58));
        $this->actingAs($owner)->postJson("/api/tables/{$this->t1->id}/order")->assertJsonPath('number', 1);
        $this->travel(5)->minutes(); // 00:03: still the same business day
        $this->postJson("/api/tables/{$this->t2->id}/order")->assertJsonPath('number', 2);

        $this->travelTo(now()->setTime(4, 58));
        $this->actingAs($owner)->postJson("/api/tables/{$this->t3()->id}/order")->assertJsonPath('number', 3);
        $this->travel(5)->minutes(); // 05:03: a new business day
        $this->postJson("/api/tables/{$this->t4()->id}/order")->assertJsonPath('number', 1);
        $this->assertSame(2, Order::distinct()->count('business_date'));
    }

    private function t3(): DiningTable
    {
        return DiningTable::create(['name' => 'T3', 'area' => 'Terrace']);
    }

    private function t4(): DiningTable
    {
        return DiningTable::create(['name' => 'T4', 'area' => 'Terrace']);
    }

    public function test_pos_menu_lists_only_what_can_be_sold(): void
    {
        $this->isombe->update(['active' => false]);
        $this->bar->update(['active' => false]);

        $menu = $this->actingAs($this->waiter())->getJson('/api/pos/menu')->assertOk();
        $this->assertSame(['Food'], $menu->json('data.*.name'), 'Drinks has nothing to sell');
        $this->assertSame(['Desserts', 'Mains'], $menu->json('data.0.categories.*.name'));
        $this->assertSame(['Brochette'], $menu->json('data.0.categories.1.items.*.name'));
        $this->assertSame(3500, $menu->json('data.0.categories.1.items.0.price'));
    }

    public function test_floor_shows_order_totals_and_unsent_counts(): void
    {
        $alice = $this->waiter([], $this->t1);
        $orderId = $this->openOrder($alice, $this->t1);
        $this->addLine($orderId, $this->brochette, 2);
        $this->send($orderId);
        $this->addLine($orderId, $this->primus);

        $this->getJson('/api/pos/tables')->assertOk()
            ->assertJsonPath('data.0.status', 'occupied')
            ->assertJsonPath('data.0.order.total', 8500)
            ->assertJsonPath('data.0.order.draft_count', 1)
            ->assertJsonPath('data.0.waiter.id', $alice->id);
    }
}
