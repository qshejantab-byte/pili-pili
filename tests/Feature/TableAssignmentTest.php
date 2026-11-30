<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\TableAssignment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/** Phase 2, step 1: tables are given to waiters; a waiter sees only their tables unless allowed to see all. */
class TableAssignmentTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
    }

    public function test_manager_assigns_tables_and_the_waiter_sees_only_those(): void
    {
        $alice = $this->waiter();
        $bob = $this->waiter(['orders.reprint']);
        $manager = $this->userWith(['tables.assign'], 'Floor manager');

        $this->actingAs($manager)->postJson('/api/table-assignments', ['user_id' => $alice->id, 'table_ids' => [$this->t1->id]])
            ->assertOk()->assertJsonPath('tables.0.waiter.name', $alice->name);
        $this->assertSame(1, AuditLog::where('action', 'table.assigned')->where('entity_id', $this->t1->id)->count());

        $this->actingAs($alice)->getJson('/api/pos/tables')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'T1')->assertJsonPath('data.0.mine', true);
        $this->actingAs($bob)->getJson('/api/pos/tables')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_view_all_sees_every_active_table(): void
    {
        $this->t2->update(['active' => false]);
        $captain = $this->waiter(['tables.view_all']);

        $this->actingAs($captain)->getJson('/api/pos/tables')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_moving_a_served_table_needs_the_transfer_permission_and_moves_its_order(): void
    {
        $alice = $this->waiter([], $this->t1);
        $bob = $this->waiter(['orders.reprint']);
        $orderId = $this->openOrder($alice, $this->t1);

        $assigner = $this->userWith(['tables.assign'], 'Assigner');
        $this->actingAs($assigner)->postJson('/api/table-assignments', ['user_id' => $bob->id, 'table_ids' => [$this->t1->id]])
            ->assertForbidden();
        $this->assertSame($alice->id, $this->t1->currentAssignment()->value('user_id'));

        $mover = $this->userWith(['tables.transfer'], 'Mover');
        $this->actingAs($mover)->postJson('/api/table-assignments', ['user_id' => $bob->id, 'table_ids' => [$this->t1->id]])
            ->assertOk();

        $this->assertSame($bob->id, $this->t1->currentAssignment()->value('user_id'));
        $this->assertSame($bob->id, Order::find($orderId)->waiter_id);
        $this->assertSame(2, TableAssignment::where('dining_table_id', $this->t1->id)->count(), 'history is kept');
        $this->assertNotNull(AuditLog::where('action', 'table.transferred')->first());
        $this->assertNotNull(AuditLog::where('action', 'order.waiter_changed')->first());

        // Alice lost the table: her old order is now Bob's.
        $this->actingAs($alice)->getJson("/api/orders/{$orderId}")->assertForbidden();
        $this->actingAs($bob)->getJson("/api/orders/{$orderId}")->assertOk();
    }

    public function test_tables_can_only_be_given_to_users_who_can_take_orders(): void
    {
        $cashier = $this->userWith(['payments.take'], 'Cashier');
        $inactive = $this->waiter();
        $inactive->update(['active' => false]);

        $this->actingAs($this->owner());
        $this->postJson('/api/table-assignments', ['user_id' => $cashier->id, 'table_ids' => [$this->t1->id]])->assertJsonValidationErrors('user_id');
        $this->postJson('/api/table-assignments', ['user_id' => $inactive->id, 'table_ids' => [$this->t1->id]])->assertJsonValidationErrors('user_id');
        $this->postJson('/api/table-assignments', ['user_id' => $this->waiter()->id, 'table_ids' => [999999]])->assertJsonValidationErrors('table_ids');
        $this->assertDatabaseCount('table_assignments', 0);
    }

    public function test_releasing_tables(): void
    {
        $alice = $this->waiter([], $this->t1);
        $this->assign($this->waiter(['orders.reprint']), $this->t2);

        $this->actingAs($this->userWith(['tables.assign'], 'Assigner'))
            ->postJson('/api/table-assignments/release', ['table_ids' => [$this->t1->id, $this->t2->id]])->assertOk()
            ->assertJsonPath('tables.0.waiter', null)->assertJsonPath('tables.1.waiter', null);

        $this->actingAs($alice)->getJson('/api/pos/tables')->assertJsonCount(0, 'data');
        $this->assertSame(2, AuditLog::where('action', 'table.released')->count());

        $this->actingAs($this->userWith(['tables.transfer'], 'Mover'))
            ->postJson('/api/table-assignments/release', ['table_ids' => [$this->t1->id]])->assertForbidden();
    }

    public function test_the_list_shows_eligible_waiters_only(): void
    {
        $alice = $this->waiter();
        $cashier = $this->userWith(['payments.take'], 'Cashier');
        $owner = $this->owner();

        $waiters = $this->actingAs($owner)->getJson('/api/table-assignments')->assertOk()->assertJsonCount(2, 'tables')->json('waiters.*.id');
        $this->assertContains($alice->id, $waiters);
        $this->assertContains($owner->id, $waiters, 'the Owner can serve tables too');
        $this->assertNotContains($cashier->id, $waiters);
    }

    public function test_assignment_routes_refuse_others(): void
    {
        $waiter = $this->waiter();
        $this->getJson('/api/table-assignments')->assertUnauthorized();

        $this->actingAs($waiter);
        $this->getJson('/api/table-assignments')->assertForbidden();
        $this->postJson('/api/table-assignments', ['user_id' => $waiter->id, 'table_ids' => [$this->t1->id]])->assertForbidden();
        $this->postJson('/api/table-assignments/release', ['table_ids' => [$this->t1->id]])->assertForbidden();
        $this->actingAs($this->userWith(['orders.create'], 'No tables'))->getJson('/api/pos/tables')->assertForbidden();
    }

    public function test_the_database_allows_one_current_waiter_per_table(): void
    {
        $this->assign($this->waiter(), $this->t1);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->assign($this->waiter(['orders.reprint']), $this->t1);
    }
}
