<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\PriceRule;
use App\Models\Receipt;
use App\Models\Sponsor;
use App\Models\User;
use App\Models\VenueEvent;
use App\Services\Orders\PriceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Phase 6: price rules, events and sponsors. Friday 4 December 2026, Africa/Kigali.
 * Base prices: Brochette 3 500, Isombe 2 500 (Mains), Cake 2 000 (Desserts), Primus 1 500 (Beer).
 */
class PricingTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private const FRIDAY = 16; // bit for ISO day 5

    private User $owner;

    private User $pricer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo($this->at('2026-12-04 17:30'));
        $this->seedBilling();
        $this->seedControls();
        $this->owner = $this->owner();
        $this->pricer = $this->userWith(['prices.manage', 'events.manage', 'sponsors.manage', 'reports.sponsors'], 'Pricing');
    }

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Africa/Kigali');
    }

    private function beer(): Category
    {
        return Category::where('name', 'Beer')->sole();
    }

    private function rule(array $data): PriceRule
    {
        return PriceRule::create([
            'name' => 'Rule', 'days' => PriceRule::ALL_DAYS, 'start_time' => '17:00:00', 'end_time' => '19:00:00',
            'type' => 'percent', 'value' => 2_000, 'priority' => 0, 'active' => true, 'created_by' => $this->owner->id, ...$data,
        ]);
    }

    private function event(string $from, string $to, array $extra = []): VenueEvent
    {
        return VenueEvent::create(['name' => 'Match night', 'starts_at' => $this->at($from), 'ends_at' => $this->at($to), 'created_by' => $this->owner->id, ...$extra]);
    }

    private function priceOf($item, string $local): int
    {
        return app(PriceResolver::class)->resolve($item->fresh(), $this->at($local))->unitPrice;
    }

    // ── Calculation ──

    public function test_each_rule_type_gives_an_exact_integer_price(): void
    {
        $percent = $this->rule(['item_id' => $this->primus->id, 'type' => 'percent', 'value' => 1_250]);
        $this->assertSame(1_312, $percent->priceFor(1_500), '12.5 % of 1 500 = 187.5 → 188 off (half up)');
        $this->assertSame(3_062, $percent->priceFor(3_500), '437.5 → 438 off');
        $fixed = $this->rule(['item_id' => $this->primus->id, 'type' => 'fixed', 'value' => 400]);
        $this->assertSame(1_100, $fixed->priceFor(1_500));
        $this->assertSame(0, $fixed->priceFor(300), 'never below zero');
        $set = $this->rule(['item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_800]);
        $this->assertSame(1_800, $set->priceFor(1_500), 'a set price may be higher (event pricing)');
    }

    public function test_the_most_specific_rule_wins_and_rules_never_stack(): void
    {
        $this->rule(['name' => 'Beer hour', 'category_id' => $this->beer()->id, 'type' => 'percent', 'value' => 2_000]);   // 1 200
        $this->assertSame(1_200, $this->priceOf($this->primus, '2026-12-04 17:30'));

        $this->rule(['name' => 'Primus hour', 'item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_000]);
        $this->assertSame(1_000, $this->priceOf($this->primus, '2026-12-04 17:30'), 'item rule beats category rule; no 20 % on top');

        $event = $this->event('2026-12-04 17:00', '2026-12-04 23:00');
        $this->rule(['name' => 'Match Primus', 'category_id' => $this->beer()->id, 'event_id' => $event->id, 'days' => null, 'start_time' => null, 'end_time' => null, 'type' => 'price', 'value' => 1_300]);
        $this->assertSame(1_300, $this->priceOf($this->primus, '2026-12-04 17:30'), 'an event rule beats a weekly rule, even a category one');

        $event->update(['active' => false]);
        $this->assertSame(1_000, $this->priceOf($this->primus, '2026-12-04 17:30'), 'a switched-off event no longer applies');
        $this->assertSame(3_500, $this->priceOf($this->brochette, '2026-12-04 17:30'), 'other items keep their base price');
    }

    public function test_priority_then_age_decide_between_equally_specific_rules(): void
    {
        $a = $this->rule(['name' => 'A', 'category_id' => $this->beer()->id, 'type' => 'fixed', 'value' => 100]);
        $b = $this->rule(['name' => 'B', 'category_id' => $this->beer()->id, 'type' => 'fixed', 'value' => 200]);
        $this->assertSame(1_400, $this->priceOf($this->primus, '2026-12-04 18:00'), 'same priority: the older rule (A)');
        $b->update(['priority' => 5]);
        $this->assertSame(1_300, $this->priceOf($this->primus, '2026-12-04 18:00'), 'higher priority wins');
        $a->update(['active' => false]);
        $b->update(['active' => false]);
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-04 18:00'), 'disabled rules never apply');
    }

    public function test_time_window_boundaries_are_exact(): void
    {
        $this->rule(['item_id' => $this->primus->id, 'days' => self::FRIDAY, 'type' => 'price', 'value' => 1_000]);

        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-04 16:59:59'));
        $this->assertSame(1_000, $this->priceOf($this->primus, '2026-12-04 17:00:00'), 'start is included');
        $this->assertSame(1_000, $this->priceOf($this->primus, '2026-12-04 18:59:59'));
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-04 19:00:00'), 'end is excluded');
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-03 17:30'), 'Thursday is not ticked');
    }

    public function test_a_window_past_midnight_belongs_to_the_night_it_opened(): void
    {
        $this->rule(['item_id' => $this->primus->id, 'days' => self::FRIDAY, 'start_time' => '22:00:00', 'end_time' => '02:00:00',
            'valid_until' => '2026-12-04', 'type' => 'price', 'value' => 1_000]);

        $this->assertSame(1_000, $this->priceOf($this->primus, '2026-12-04 23:30'));
        $this->assertSame(1_000, $this->priceOf($this->primus, '2026-12-05 01:59'), 'Saturday 01:59 is still Friday night, even after valid_until');
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-05 02:00'));
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-05 23:00'), 'Saturday night is not ticked');
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-11 23:00'), 'expired after valid_until');
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-04 21:59'));
    }

    public function test_prices_follow_kigali_time_whatever_timezone_the_moment_is_given_in(): void
    {
        $this->rule(['item_id' => $this->primus->id, 'days' => self::FRIDAY, 'type' => 'price', 'value' => 1_000]);
        $resolver = app(PriceResolver::class);

        // 15:30 UTC = 17:30 in Kigali (UTC+2): inside the window. 17:30 UTC = 19:30 in Kigali: outside.
        $this->assertSame(1_000, $resolver->resolve($this->primus, CarbonImmutable::parse('2026-12-04 15:30', 'UTC'))->unitPrice);
        $this->assertSame(1_500, $resolver->resolve($this->primus, CarbonImmutable::parse('2026-12-04 17:30', 'UTC'))->unitPrice);
        $this->assertSame(1_000, $resolver->resolve($this->primus, CarbonImmutable::parse('2026-12-04 10:30', 'America/New_York'))->unitPrice);
    }

    public function test_event_bounds_dates_and_statuses(): void
    {
        $event = $this->event('2026-12-05 18:00', '2026-12-06 01:00');
        $rule = $this->rule(['item_id' => $this->primus->id, 'event_id' => $event->id, 'days' => null, 'start_time' => null, 'end_time' => null, 'type' => 'price', 'value' => 1_200]);
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-05 17:59:59'));
        $this->assertSame(1_200, $this->priceOf($this->primus, '2026-12-05 18:00'));
        $this->assertSame(1_200, $this->priceOf($this->primus, '2026-12-06 00:59:59'));
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-06 01:00'));

        $this->assertSame('upcoming', $rule->fresh()->status($this->at('2026-12-05 12:00')));
        $this->assertSame('active', $rule->fresh()->status($this->at('2026-12-05 20:00')));
        $this->assertSame('expired', $rule->fresh()->status($this->at('2026-12-06 02:00')));
        $weekly = $this->rule(['item_id' => $this->cake->id, 'valid_from' => '2026-12-10', 'valid_until' => '2026-12-20']);
        $this->assertSame('upcoming', $weekly->status($this->at('2026-12-04 18:00')));
        $this->assertSame('active', $weekly->status($this->at('2026-12-12 18:00')));
        $this->assertSame('scheduled', $weekly->status($this->at('2026-12-12 10:00')));
        $this->assertSame('expired', $weekly->status($this->at('2026-12-21 10:00')));
        $weekly->update(['active' => false]);
        $this->assertSame('disabled', $weekly->status($this->at('2026-12-12 18:00')));
    }

    // ── Orders, bills, history ──

    public function test_order_lines_snapshot_the_rule_and_later_edits_never_change_history(): void
    {
        $sponsor = Sponsor::create(['name' => 'Brewery']);
        $rule = $this->rule(['name' => 'Happy hour', 'item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_000, 'sponsor_id' => $sponsor->id]);

        $orderId = $this->sentOrder(); // 2 Brochette, 3 Primus, 1 Cake at 17:30
        $line = OrderItem::where('order_id', $orderId)->where('item_name', 'Primus')->sole();
        // The sponsor is attribution only: the venue absorbs the 500 discount, nothing is owed (phase 4b correction).
        $this->assertSame([1_500, 1_000, $rule->id, $sponsor->id, 0], [$line->base_price, $line->unit_price, $line->price_rule_id, $line->sponsor_id, $line->sponsor_share]);
        $this->assertEquals(['rule_id' => $rule->id, 'rule_name' => 'Happy hour', 'rule_version' => 1, 'type' => 'price', 'value' => 1_000,
            'base_price' => 1_500, 'unit_price' => 1_000, 'event' => null, 'sponsor' => 'Brewery'], $line->pricing);

        // Bill: 7 000 + 3 000 + 2 000 = 12 000, + 10 % = 13 200. The receipt names the rule.
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->assertCreated()->json('bills.0');
        $this->assertSame([12_000, 13_200], [$bill['subtotal'], $bill['total']]);
        $this->assertSame('Happy hour', collect($bill['lines'])->firstWhere('item_name', 'Primus')['price_rule']);
        $this->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 13_200)->assertCreated();
        $receipt = Receipt::where('bill_id', $bill['id'])->sole()->payload;

        // The rule is renamed, repriced, then switched off; the item's base price changes too.
        $this->actingAs($this->pricer)->patchJson("/api/price-rules/{$rule->id}", ['version' => 1, 'name' => 'Old deal', 'value' => 700])->assertOk()->assertJsonPath('version', 2);
        $this->patchJson("/api/price-rules/{$rule->id}", ['version' => 2, 'active' => false])->assertOk();
        $this->primus->update(['base_price' => 1_800]);

        $line->refresh();
        $this->assertSame([1_500, 1_000, 0, 'Happy hour', 1], [$line->base_price, $line->unit_price, $line->sponsor_share, $line->pricing['rule_name'], $line->pricing['rule_version']]);
        $this->assertSame([12_000, 13_200, 'paid'], [Bill::find($bill['id'])->subtotal, Bill::find($bill['id'])->total, Bill::find($bill['id'])->status]);
        $this->assertEquals($receipt, Receipt::where('bill_id', $bill['id'])->sole()->payload, 'the receipt never changes');
        $this->assertSame('Happy hour', collect($receipt['lines'])->firstWhere('name', 'Primus')['price_label']);

        // A new order at the same moment gets the new base price and no rule.
        $order2 = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($order2, $this->primus)->assertSuccessful();
        $this->assertSame([1_800, null], [OrderItem::where('order_id', $order2)->sole()->unit_price, OrderItem::where('order_id', $order2)->sole()->price_rule_id]);
    }

    public function test_a_draft_keeps_the_price_it_was_added_at_and_sent_lines_never_reprice(): void
    {
        $this->rule(['name' => 'Happy hour', 'item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_000]);
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->primus, 2)->assertSuccessful(); // 17:30, in the window

        $this->travelTo($this->at('2026-12-04 19:15')); // window closed
        $this->addLine($orderId, $this->primus, 1)->assertSuccessful();
        $this->send($orderId)->assertCreated();

        $prices = OrderItem::where('order_id', $orderId)->orderBy('id')->pluck('unit_price')->all();
        $this->assertSame([1_000, 1_500], $prices, 'each line keeps the price shown when it was added');
        $this->assertSame(3_500, $this->getJson("/api/orders/{$orderId}")->json('total'));
    }

    public function test_a_hand_set_price_replaces_the_rule_and_setting_it_back_restores_it(): void
    {
        $sponsor = Sponsor::create(['name' => 'Brewery']);
        $this->rule(['name' => 'Happy hour', 'item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_000, 'sponsor_id' => $sponsor->id]);
        $boss = $this->userWith(['tables.view_all', 'orders.view_all', 'orders.create', 'orders.edit_draft', 'pricing.override'], 'Boss');
        $orderId = $this->openOrder($boss, $this->t1);
        $this->addLine($orderId, $this->primus)->assertSuccessful();
        $line = OrderItem::where('order_id', $orderId)->sole();

        $this->patchJson("/api/orders/{$orderId}/items/{$line->id}", ['unit_price' => 1_200])->assertOk();
        $line->refresh();
        $this->assertSame([1_200, 0, $boss->id], [$line->unit_price, $line->sponsor_share, $line->price_overridden_by]);
        $this->assertNull($line->priceLabel());

        $this->patchJson("/api/orders/{$orderId}/items/{$line->id}", ['unit_price' => 1_000])->assertOk();
        $line->refresh();
        $this->assertSame([1_000, 0, null], [$line->unit_price, $line->sponsor_share, $line->price_overridden_by], 'back to the rule price restores the rule');
        $this->assertSame('Happy hour', $line->priceLabel());

        // Without pricing.override, a client cannot choose a price.
        $this->actingAs($this->waiterUser)->addLine($this->openOrder($this->waiterUser, $this->t1), $this->primus, 1, ['unit_price' => 1])->assertForbidden();
    }

    public function test_discount_service_charge_voids_and_day_close_stay_consistent_with_rule_prices(): void
    {
        $sponsor = Sponsor::create(['name' => 'Brewery']);
        $event = $this->event('2026-12-04 17:00', '2026-12-04 23:00');
        $this->rule(['name' => 'Match beer', 'category_id' => $this->beer()->id, 'event_id' => $event->id, 'days' => null, 'start_time' => null, 'end_time' => null,
            'type' => 'percent', 'value' => 3_000, 'sponsor_id' => $sponsor->id]); // Primus 1 050; the venue absorbs 450 each

        $orderId = $this->sentOrder(); // 7 000 + 3 150 + 2 000 = 12 150
        $this->actingAs($this->supervisor)->voidLine($orderId, OrderItem::where('order_id', $orderId)->where('item_name', 'Primus')->sole()->id, 1)->assertCreated();
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0'); // 11 100
        $this->assertSame(11_100, $bill['subtotal']);
        $this->actingAs($this->manager)->postJson("/api/bills/{$bill['id']}/discount", ['type' => 'percent', 'value' => 10, 'reason' => 'Regular'])->assertSuccessful();
        $bill = $this->activeBill($orderId);
        // 10 % of 11 100 = 1 110 → 9 990; service charge 10 % = 999 → 10 989.
        $this->assertSame([1_110, 999, 10_989], [$bill->discount, $bill->service_charge, $bill->total]);
        $this->openShift($this->cashier);
        $this->pay($bill->id, 'cash', 10_989)->assertCreated();
        $this->actingAs($this->cashier)->postJson('/api/shifts/'.DB::table('shifts')->where('user_id', $this->cashier->id)->value('id').'/close', ['counted_cash' => 20_989])->assertOk();

        $report = $this->actingAs($this->supervisor)->getJson('/api/day-close')->assertOk()->json('report');
        $this->assertTrue($report['reconciliation']['ok'], json_encode($report['reconciliation']));
        $this->assertSame([12_150, 1_050, 1_110, 999, 10_989], [$report['sales']['gross'], $report['sales']['voided'], $report['sales']['discounts'], $report['sales']['service_charge'], $report['sales']['net']]);
        // Promotions cost the venue 2 Primus left × 450 = 900. Nothing is owed by the sponsor; sales are unchanged.
        $this->assertArrayNotHasKey('sponsors', $report);
        $this->assertSame([900, 2], [$report['promotions']['total_absorbed'], $report['promotions']['units']]);
        $this->assertSame(['Match beer', 'Brewery', 2_100, 900], [$report['promotions']['rules'][0]['rule'], $report['promotions']['rules'][0]['sponsor'],
            $report['promotions']['rules'][0]['sales'], $report['promotions']['rules'][0]['absorbed']]);

        $this->actingAs($this->pricer)->getJson('/api/reports/sponsors?from=2026-12-04&to=2026-12-04')->assertOk()
            ->assertJsonPath('total_absorbed', 900)->assertJsonPath('rules.0.sponsor', 'Brewery')
            ->assertJsonPath('rules.0.rule', 'Match beer')->assertJsonPath('rules.0.event', 'Match night')->assertJsonMissingPath('total');

        // A tampered price on a rule-priced line is caught by the day-close snapshot check.
        DB::table('order_items')->where('item_name', 'Primus')->update(['unit_price' => 1]);
        $this->actingAs($this->supervisor)->getJson('/api/day-close')->assertJsonPath('report.reconciliation.ok', false);
    }

    public function test_amendments_price_added_items_through_the_same_rules(): void
    {
        $this->rule(['name' => 'Happy hour', 'item_id' => $this->cake->id, 'type' => 'fixed', 'value' => 500]);
        $orderId = $this->sentOrder(); // Cake 1 500
        $bill = $this->actingAs($this->waiterUser)->billOrder($orderId)->json('bills.0');
        $this->assertSame(13_000, $bill['subtotal']); // 7 000 + 4 500 + Cake 1 500
        $this->openShift($this->supervisor);
        $this->actingAs($this->cashier)->openShift($this->cashier);
        $this->pay($bill['id'], 'cash', 14_300)->assertCreated();

        $amendment = $this->actingAs($this->supervisor)->postJson("/api/bills/{$bill['id']}/amend", ['reason' => 'Forgot a cake', 'client_uuid' => (string) Str::uuid()])->assertCreated()->json('id');
        $this->postJson("/api/amendments/{$amendment}/items", ['item_id' => $this->cake->id, 'qty' => 1, 'client_uuid' => (string) Str::uuid()])->assertSuccessful();
        $added = OrderItem::where('order_id', $orderId)->whereNotNull('amendment_id')->sole();
        $this->assertSame([1_500, 'Happy hour'], [$added->unit_price, $added->pricing['rule_name']]);
    }

    public function test_the_menu_shows_the_price_right_now_and_the_rule(): void
    {
        $this->rule(['name' => 'Happy hour', 'item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_000]);
        $items = collect($this->actingAs($this->waiterUser)->getJson('/api/pos/menu')->assertOk()->json('data'))
            ->flatMap(fn ($m) => $m['categories'])->flatMap(fn ($c) => $c['items'])->keyBy('name');
        $this->assertSame([1_000, 1_500, 'Happy hour'], [$items['Primus']['price'], $items['Primus']['base_price'], $items['Primus']['rule']['name']]);
        $this->assertSame([3_500, null], [$items['Brochette']['price'], $items['Brochette']['rule']]);
    }

    public function test_repeated_add_requests_create_one_line(): void
    {
        $this->rule(['name' => 'Happy hour', 'item_id' => $this->primus->id, 'type' => 'price', 'value' => 1_000]);
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $uuid = (string) Str::uuid();
        $this->addLine($orderId, $this->primus, 2, ['client_uuid' => $uuid])->assertSuccessful();
        $this->travelTo($this->at('2026-12-04 19:30'));
        $this->addLine($orderId, $this->primus, 2, ['client_uuid' => $uuid])->assertSuccessful(); // a retry after the window
        $this->assertSame([[2, 1_000]], OrderItem::where('order_id', $orderId)->get()->map(fn ($l) => [$l->qty, $l->unit_price])->all());
    }

    // ── Management ──

    public function test_rules_are_managed_with_validation_versions_and_an_audit_trail(): void
    {
        $this->actingAs($this->pricer);
        $base = ['name' => 'Happy hour', 'category_id' => $this->beer()->id, 'days' => 31, 'start_time' => '17:00', 'end_time' => '19:00', 'type' => 'percent', 'value' => 2_000];

        $this->postJson('/api/price-rules', ['name' => 'x', 'type' => 'percent', 'value' => 10])->assertJsonValidationErrors(['item_id', 'days', 'start_time', 'end_time']);
        $this->postJson('/api/price-rules', [...$base, 'item_id' => $this->primus->id])->assertJsonValidationErrors('item_id');
        $this->postJson('/api/price-rules', [...$base, 'value' => 10_001])->assertJsonValidationErrors('value');
        $this->postJson('/api/price-rules', [...$base, 'type' => 'fixed', 'value' => 0])->assertJsonValidationErrors('value');
        $this->postJson('/api/price-rules', [...$base, 'end_time' => '17:00'])->assertJsonValidationErrors('end_time');
        $event = $this->event('2026-12-05 18:00', '2026-12-05 23:00');
        $this->postJson('/api/price-rules', [...$base, 'event_id' => $event->id])->assertJsonValidationErrors('event_id');
        $this->postJson('/api/price-rules', [...$base, 'sponsor_id' => Sponsor::create(['name' => 'Gone', 'active' => false])->id])->assertJsonValidationErrors('sponsor_id');

        $id = $this->postJson('/api/price-rules', $base)->assertCreated()->assertJsonPath('status', 'active')->assertJsonPath('target.name', 'Beer')->json('id');
        $this->patchJson("/api/price-rules/{$id}", ['version' => 1, 'value' => 2_500])->assertOk()->assertJsonPath('version', 2);
        $this->patchJson("/api/price-rules/{$id}", ['version' => 1, 'value' => 3_000])->assertStatus(409)->assertJsonPath('code', 'stale_rule');
        $this->patchJson("/api/price-rules/{$id}", ['version' => 2, 'active' => false])->assertOk()->assertJsonPath('status', 'disabled');
        // Switching the schedule to an event clears the weekly window.
        $this->patchJson("/api/price-rules/{$id}", ['version' => 3, 'event_id' => $event->id])->assertOk()->assertJsonPath('days', null)->assertJsonPath('event.name', 'Match night');

        $this->assertSame(['price_rule.created', 'price_rule.updated', 'price_rule.deactivated', 'price_rule.updated'],
            AuditLog::where('entity_type', 'price_rule')->orderBy('id')->pluck('action')->all());
        $history = $this->getJson("/api/price-rules/{$id}")->assertOk()->json('history');
        $this->assertCount(4, $history);
        $this->assertSame(['price_rule.created', 'Happy hour'], [$history[3]['action'], $history[3]['after']['name']]);
        $this->assertSame([2_000, 2_500], [$history[2]['before']['value'], $history[2]['after']['value']], 'the edit records before and after');

        // Unused rules can be deleted; used ones only switched off.
        $this->deleteJson("/api/price-rules/{$id}")->assertNoContent();
        $used = $this->rule(['item_id' => $this->primus->id]);
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->primus)->assertSuccessful();
        $this->actingAs($this->pricer)->deleteJson("/api/price-rules/{$used->id}")->assertStatus(409)->assertJsonPath('code', 'rule_in_use');
        $this->assertTrue(AuditLog::where('action', 'price_rule.deleted')->exists());
    }

    public function test_the_preview_lists_affected_prices_and_explains_overlaps(): void
    {
        $this->rule(['name' => 'Primus hour', 'item_id' => $this->primus->id, 'days' => self::FRIDAY, 'type' => 'price', 'value' => 1_000]);

        $preview = $this->actingAs($this->pricer)->postJson('/api/price-rules/preview', [
            'name' => 'Beer hour', 'category_id' => $this->beer()->id, 'days' => PriceRule::ALL_DAYS, 'start_time' => '18:00', 'end_time' => '20:00', 'type' => 'percent', 'value' => 2_000,
        ])->assertOk()->json();

        $this->assertSame([['name' => 'Primus', 'base' => 1_500, 'price' => 1_200]], collect($preview['items'])->map(fn ($i) => ['name' => $i['name'], 'base' => $i['base_price'], 'price' => $i['price']])->all());
        $this->assertCount(1, $preview['conflicts']);
        $this->assertSame(['Primus hour', 'other', 'item_beats_category'], [$preview['conflicts'][0]['rule']['name'], $preview['conflicts'][0]['winner'], $preview['conflicts'][0]['reason']]);
        $this->assertSame('2026-12-04T18:00:00+02:00', $preview['conflicts'][0]['overlap_from'], 'first overlap: tonight 18:00–19:00');
        $this->assertSame('2026-12-04T18:00:00+02:00', $preview['next'][0]['from']);

        // A window that never meets the other rule's has no conflict.
        $quiet = $this->postJson('/api/price-rules/preview', [
            'name' => 'Morning', 'category_id' => $this->beer()->id, 'days' => PriceRule::ALL_DAYS, 'start_time' => '09:00', 'end_time' => '11:00', 'type' => 'fixed', 'value' => 100,
        ])->json();
        $this->assertSame([], $quiet['conflicts']);
    }

    public function test_events_and_sponsors_are_managed_and_permissions_are_enforced_on_the_server(): void
    {
        $this->actingAs($this->pricer);
        $this->postJson('/api/events', ['name' => 'Concert', 'starts_at' => '2026-12-05T20:00', 'ends_at' => '2026-12-05T19:00'])->assertJsonValidationErrors('ends_at');
        $eventId = $this->postJson('/api/events', ['name' => 'Concert', 'starts_at' => '2026-12-05T20:00', 'ends_at' => '2026-12-06T01:00'])->assertCreated()->json('id');
        $this->getJson('/api/events')->assertJsonPath('data.0.status', 'upcoming');
        $sponsorId = $this->postJson('/api/sponsors', ['name' => 'Brewery'])->assertCreated()->json('id');
        $this->postJson('/api/sponsors', ['name' => 'Brewery'])->assertJsonValidationErrors('name');

        $rule = $this->postJson('/api/price-rules', ['name' => 'Concert beer', 'item_id' => $this->primus->id, 'event_id' => $eventId, 'type' => 'price', 'value' => 1_000, 'sponsor_id' => $sponsorId])
            ->assertCreated()->json();
        $this->assertSame('upcoming', $rule['status']);
        $this->deleteJson("/api/events/{$eventId}")->assertStatus(409);

        // A switched-off sponsor (the sponsorship ended) stops the offers presented with it.
        $this->patchJson("/api/sponsors/{$sponsorId}", ['active' => false])->assertOk();
        $this->assertSame(1_500, $this->priceOf($this->primus, '2026-12-05 21:00'));

        $waiter = $this->waiterUser;
        $this->actingAs($waiter);
        foreach ([['get', '/api/price-rules'], ['post', '/api/price-rules'], ['post', '/api/price-rules/preview'], ['patch', "/api/price-rules/{$rule['id']}"],
            ['post', '/api/events'], ['post', '/api/sponsors'], ['get', '/api/reports/sponsors']] as [$method, $url]) {
            $this->json($method, $url, [])->assertForbidden();
        }
        $onlyPrices = $this->userWith(['prices.manage'], 'Prices only');
        $this->actingAs($onlyPrices)->getJson('/api/events')->assertOk();
        $this->postJson('/api/events', ['name' => 'X', 'starts_at' => '2026-12-05T20:00', 'ends_at' => '2026-12-05T21:00'])->assertForbidden();
        $this->postJson('/api/sponsors', ['name' => 'X'])->assertForbidden();
        $this->getJson('/api/reports/sponsors')->assertForbidden();
        $this->assertTrue(AuditLog::where('action', 'access.denied')->exists());
    }

    public function test_the_database_refuses_inconsistent_rules_and_snapshots(): void
    {
        $this->expectException(QueryException::class);
        DB::table('price_rules')->insert(['name' => 'Bad', 'item_id' => $this->primus->id, 'category_id' => $this->beer()->id, 'days' => 1,
            'start_time' => '10:00', 'end_time' => '11:00', 'type' => 'percent', 'value' => 100, 'created_by' => $this->owner->id]);
    }

    public function test_a_sponsor_share_needs_a_sponsor_and_cannot_exceed_the_base_price(): void
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->primus)->assertSuccessful();
        $this->expectException(QueryException::class);
        DB::table('order_items')->where('order_id', $orderId)->update(['sponsor_share' => 100]);
    }
}
