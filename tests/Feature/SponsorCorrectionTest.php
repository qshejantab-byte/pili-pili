<?php

namespace Tests\Feature;

use App\Models\AccountingCorrection;
use App\Models\DayClose;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\Pricing\SponsorCorrection;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Phase 4b correction: sponsors do not reimburse promotional discounts; the venue absorbs them.
 * New sales record nothing as owed. Historical sponsor amounts from phase 6 stay as recorded (order lines and
 * closed snapshots are never rewritten) and are covered by one documented correction per business day.
 */
class SponsorCorrectionTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private Sponsor $sponsor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 18:00', 'Africa/Kigali'));
        $this->seedBilling();
        $this->seedControls();
        $this->sponsor = Sponsor::create(['name' => 'Brewery']);
        PriceRule::create(['name' => 'Match beer', 'item_id' => $this->primus->id, 'days' => 127, 'start_time' => '17:00', 'end_time' => '19:00',
            'type' => 'price', 'value' => 1_000, 'sponsor_id' => $this->sponsor->id, 'created_by' => $this->owner()->id]);
    }

    public function test_a_sponsored_promotion_is_a_venue_cost_not_a_receivable(): void
    {
        $orderId = $this->sentOrder(); // 2 × 3 500 + 3 × 1 000 + 2 000 = 12 000 (+10 % = 13 200)
        $line = OrderItem::where('order_id', $orderId)->where('item_name', 'Primus')->sole();
        $this->assertSame([1_000, 0, $this->sponsor->id, 'Brewery'], [$line->unit_price, $line->sponsor_share, $line->sponsor_id, $line->pricing['sponsor']]);

        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 13_200)->assertCreated();

        $report = $this->actingAs($this->supervisor)->getJson('/api/day-close')->json('report');
        $this->assertSame([13_200, 13_200, 13_200], [$report['sales']['net'], $report['sales']['paid'], $report['money']['net']], 'customers paid 13 200: that is all the income');
        $this->assertSame(1_500, $report['promotions']['total_absorbed'], '3 × (1 500 − 1 000) given away by the venue');
        $this->assertArrayNotHasKey('sponsors', $report);
        $this->assertTrue($report['reconciliation']['ok']);
        $this->assertSame([], $report['promotions']['corrections']);
    }

    public function test_historical_sponsor_amounts_are_documented_never_rewritten(): void
    {
        // Phase 6 data: a line with a sponsor share, on a day that was closed with a "sponsors owe" figure.
        $orderId = $this->sentOrder();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 13_200)->assertCreated();
        $shiftId = DB::table('shifts')->where('user_id', $this->cashier->id)->value('id');
        $this->actingAs($this->cashier)->postJson("/api/shifts/{$shiftId}/close", ['counted_cash' => 23_200])->assertOk();
        DB::table('order_items')->where('order_id', $orderId)->where('item_name', 'Primus')->update(['sponsor_share' => 500]); // as phase 6 recorded it
        $this->actingAs($this->supervisor)->postJson('/api/day-close', ['business_date' => '2026-12-04', 'client_uuid' => (string) Str::uuid()])->assertCreated();
        $closed = DayClose::sole();
        $snapshot = $closed->snapshot;

        $this->assertSame(1, app(SponsorCorrection::class)->record());
        $this->assertSame(0, app(SponsorCorrection::class)->record(), 'idempotent');

        $correction = AccountingCorrection::sole();
        $this->assertSame(['sponsor_not_receivable', '2026-12-04', 1_500, 1, true],
            [$correction->kind, $correction->business_date->toDateString(), $correction->details['legacy_sponsor_total'], $correction->details['lines'], $correction->details['day_closed_before_correction']]);
        $this->assertSame(500, OrderItem::where('order_id', $orderId)->where('item_name', 'Primus')->value('sponsor_share'), 'the line is kept as recorded');
        $this->assertEquals($snapshot, $closed->refresh()->snapshot, 'the closed snapshot is never rewritten');

        // The closed day is shown with its correction; reports never present the legacy figure as owed.
        $this->getJson('/api/day-close?date=2026-12-04')->assertOk()
            ->assertJsonPath('corrections.0.kind', 'sponsor_not_receivable')->assertJsonPath('corrections.0.details.legacy_sponsor_total', 1_500);
        $this->actingAs(User::where('is_owner', true)->sole())->getJson('/api/reports/sponsors?from=2026-12-04&to=2026-12-04')->assertOk()
            ->assertJsonPath('total_absorbed', 1_500)->assertJsonPath('corrections.0.kind', 'sponsor_not_receivable')->assertJsonMissingPath('sponsors');

        $this->expectException(LogicException::class);
        $correction->update(['summary' => 'changed']);
    }

    public function test_legacy_amounts_do_not_break_the_reconciliation_of_an_open_day(): void
    {
        $orderId = $this->sentOrder();
        DB::table('order_items')->where('order_id', $orderId)->where('item_name', 'Primus')->update(['sponsor_share' => 500]);
        $this->actingAs($this->supervisor)->getJson('/api/day-close')->assertJsonPath('report.reconciliation.ok', true);
    }
}
