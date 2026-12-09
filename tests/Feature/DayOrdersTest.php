<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/** Front office "Orders": one business day, a person's own orders, or everyone's with orders.view_all. */
class DayOrdersTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
    }

    private function order($user, $table, array $lines, bool $send = true): int
    {
        $id = $this->actingAs($user)->postJson("/api/tables/{$table->id}/order")->assertSuccessful()->json('id');
        foreach ($lines as [$item, $qty]) {
            $this->addLine($id, $item, $qty)->assertSuccessful();
        }
        if ($send) {
            $this->send($id)->assertCreated();
        }

        return $id;
    }

    public function test_a_waiter_sees_only_the_orders_they_serve_today(): void
    {
        $alice = $this->waiter([], $this->t1);
        $bob = $this->waiter([], $this->t2);
        $mine = $this->order($alice, $this->t1, [[$this->primus, 2], [$this->brochette, 1]]);
        $this->addLine($mine, $this->cake)->assertSuccessful(); // not sent yet
        $this->order($bob, $this->t2, [[$this->isombe, 1]]);

        $res = $this->actingAs($alice)->getJson('/api/pos/orders')->assertOk()->assertJsonPath('all', false);
        $this->assertCount(1, $res->json('orders'));
        $res->assertJsonPath('orders.0.id', $mine)->assertJsonPath('orders.0.table', 'T1')->assertJsonPath('orders.0.status', 'open')
            ->assertJsonPath('orders.0.waiter.id', $alice->id)
            ->assertJsonPath('orders.0.items', [['name' => 'Primus', 'qty' => 2], ['name' => 'Brochette', 'qty' => 1]])
            ->assertJsonPath('orders.0.amount', 2 * 1500 + 3500)->assertJsonPath('orders.0.not_sent', 1)->assertJsonPath('orders.0.bill_total', null);
    }

    public function test_see_all_orders_shows_everyone_with_the_waiters_name_and_bill_totals(): void
    {
        $alice = $this->waiter([], $this->t1);
        $bob = $this->waiter([], $this->t2);
        $a = $this->order($alice, $this->t1, [[$this->primus, 1]]);
        $b = $this->order($bob, $this->t2, [[$this->isombe, 2]]);
        $owner = $this->owner();
        $this->actingAs($owner)->postJson("/api/orders/{$b}/bills", ['client_uuid' => (string) Str::uuid()])->assertCreated();

        $manager = $this->userWith(['orders.view_all', 'tables.view_all'], 'Manager');
        $orders = collect($this->actingAs($manager)->getJson('/api/pos/orders')->assertOk()->assertJsonPath('all', true)->json('orders'))->keyBy('id');
        $this->assertSame([$a, $b], $orders->keys()->sort()->values()->all());
        $this->assertSame($alice->name, $orders[$a]['waiter']['name']);
        $this->assertSame(['billed', 5000], [$orders[$b]['status'], $orders[$b]['amount']]);
        $this->assertNotNull($orders[$b]['bill_total']);
    }

    public function test_one_day_at_a_time_and_only_for_staff_who_take_or_see_orders(): void
    {
        $alice = $this->waiter([], $this->t1);
        $id = $this->order($alice, $this->t1, [[$this->primus, 1]]);
        $today = Order::findOrFail($id)->business_date->toDateString();
        Order::whereKey($id)->update(['business_date' => '2026-01-15']); // yesterday's order

        $this->actingAs($alice)->getJson('/api/pos/orders')->assertOk()->assertJsonPath('date', $today)->assertJsonCount(0, 'orders');
        $this->getJson('/api/pos/orders?date=2026-01-15')->assertOk()->assertJsonCount(1, 'orders');
        $this->getJson('/api/pos/orders?date=15-01-2026')->assertUnprocessable();

        $this->actingAs($this->userWith(['stock.view'], 'Storekeeper'))->getJson('/api/pos/orders')->assertForbidden();
    }
}
