<?php

namespace Tests\Feature;

use App\Models\PriceRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** The home overview shows only the blocks the user is allowed to see, from the same figures as the day close. */
class DashboardTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 18:00', 'Africa/Kigali'));
        $this->seedBilling();
        $this->seedControls();
    }

    public function test_each_block_follows_the_permissions_and_matches_the_day_close(): void
    {
        PriceRule::create(['name' => 'Happy hour', 'item_id' => $this->primus->id, 'days' => 127, 'start_time' => '17:00', 'end_time' => '19:00',
            'type' => 'price', 'value' => 1_000, 'created_by' => ($owner = $this->owner())->id]);
        $orderId = $this->sentOrder(); // 7 000 + 3 000 + 2 000 = 12 000
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0'); // 13 200
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 13_200)->assertCreated();

        $waiter = $this->actingAs($this->waiterUser)->getJson('/api/dashboard')->assertOk()->json();
        $this->assertSame('2026-12-04', $waiter['business_date']);
        foreach (['sales', 'tables', 'shifts', 'pending_payments', 'printing', 'active_rules'] as $block) {
            $this->assertArrayNotHasKey($block, $waiter, "a waiter does not see {$block}");
        }

        $seen = $this->actingAs($owner)->getJson('/api/dashboard')->assertOk()->json();
        $day = $this->getJson('/api/day-close')->json('report');
        $this->assertSame([13_200, 1, 13_200, 0, true], [$seen['sales']['net'], $seen['sales']['orders'], $seen['sales']['paid'], $seen['sales']['outstanding'], $seen['sales']['reconciled']]);
        $this->assertSame($day['sales']['net'], $seen['sales']['net']);
        $this->assertSame(['cash' => 13_200, 'momo' => 0, 'card' => 0], $seen['sales']['by_method']);
        $this->assertSame(['18' => 13_200], $seen['by_hour']);
        $this->assertSame($this->cashier->name, $seen['shifts'][0]['user']);
        $this->assertSame(0, $seen['pending_payments']);
        $this->assertSame([['id' => 1, 'name' => 'Happy hour']], $seen['active_rules']);
        $this->assertArrayHasKey('printing', $seen);
        $this->assertSame(0, $seen['open_orders']);
    }
}
