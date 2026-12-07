<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Item;
use App\Models\OrderItem;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Stock\StockLedger;
use App\Support\Qty;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Phase 8: stock items, recipes with versions, deduction on Send, voids back to stock or waste, manual movements,
 * the ledger's integrity and the report. Brochette uses 200 g beef + 10 ml oil; Primus is 1 bottle.
 */
class StockTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private User $storekeeper;

    private StockItem $beef;

    private StockItem $oil;

    private StockItem $primusBottle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->storekeeper = $this->userWith(['stock.view', 'stock.manage', 'stock.recipes', 'stock.receive', 'stock.adjust', 'stock.count', 'reports.stock'], 'Storekeeper');
        $this->actingAs($this->storekeeper);
        $this->beef = $this->stockItem('Beef', 'kg', '10');
        $this->oil = $this->stockItem('Cooking oil', 'l', '5');
        $this->primusBottle = $this->stockItem('Primus bottle', 'bottle', '48');
        $this->recipe($this->brochette, [[$this->beef, '200', 'g'], [$this->oil, '10', 'ml']])->assertOk();
        $this->recipe($this->primus, [[$this->primusBottle, '1', 'bottle']])->assertOk();
    }

    private function stockItem(string $name, string $unit, ?string $opening = null, array $extra = []): StockItem
    {
        $id = $this->postJson('/api/stock/items', ['name' => $name, 'unit' => $unit, 'opening' => $opening, 'client_uuid' => (string) Str::uuid(), ...$extra])
            ->assertCreated()->json('id');

        return StockItem::findOrFail($id);
    }

    private function recipe(Item $item, array $lines): TestResponse
    {
        return $this->putJson("/api/recipes/{$item->id}", ['lines' => array_map(fn ($l) => ['stock_item_id' => $l[0]->id, 'quantity' => $l[1], 'unit' => $l[2]], $lines)]);
    }

    private function move(StockItem $item, string $type, string $quantity, ?string $unit = null, array $extra = []): TestResponse
    {
        return $this->postJson("/api/stock/items/{$item->id}/movements", [
            'type' => $type, 'quantity' => $quantity, 'unit' => $unit ?? $item->unit, 'client_uuid' => (string) Str::uuid(), ...$extra,
        ]);
    }

    private function balance(StockItem $item): string
    {
        return Qty::format($item->fresh()->balanceMilli(), $item->unit);
    }

    /** The waiter sends $qty Brochettes on T1. Returns [order id, line]. */
    private function sendBrochettes(int $qty): array
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->brochette, $qty)->assertSuccessful();
        $this->send($orderId)->assertCreated();

        return [$orderId, OrderItem::where('order_id', $orderId)->where('item_id', $this->brochette->id)->latest('id')->first()];
    }

    // ── Stock items and units ──

    public function test_stock_items_are_created_with_a_known_level_or_marked_unknown(): void
    {
        $rice = $this->stockItem('Rice', 'kg', null, ['min_level' => '5']);
        $this->assertSame('unknown', $rice->status(), 'no opening balance: the level is not known, which is not the same as zero');
        $this->assertSame('ok', $this->beef->status());
        $this->assertSame('10', $this->balance($this->beef));
        $this->assertSame('10000.000', $this->beef->balance, 'stored in grams');

        $opening = StockMovement::where('stock_item_id', $this->beef->id)->sole();
        $this->assertSame(['opening', '10000.000', $this->storekeeper->id], [$opening->type, $opening->quantity, $opening->user_id]);
        $this->assertNotNull(AuditLog::where('action', 'stock_item.created')->where('entity_id', $rice->id)->first());

        $this->move($rice, 'count', '0', 'kg', ['reason' => 'Shelf empty'])->assertCreated();
        $this->assertSame('out', $rice->fresh()->status(), 'counted at zero: now known to be out');
        $this->move($rice, 'receive', '4')->assertCreated();
        $this->assertSame('low', $rice->fresh()->status());

        $this->getJson('/api/stock')->assertOk()->assertJsonPath('items.0.name', 'Beef')->assertJsonPath('items.0.balance', '10')
            ->assertJsonPath('items.3.status', 'low')->assertJsonPath('items.3.min_level', '5');
    }

    public function test_editing_a_stock_item_keeps_its_unit_kind_and_names_unique(): void
    {
        $this->patchJson("/api/stock/items/{$this->beef->id}", ['unit' => 'g', 'min_level' => '2500'])->assertOk()
            ->assertJsonPath('balance', '10000')->assertJsonPath('min_level', '2500');
        $this->assertSame('2500.000', $this->beef->fresh()->min_level, '2.5 kg, stored in grams');
        $this->patchJson("/api/stock/items/{$this->beef->id}", ['unit' => 'l'])->assertUnprocessable()->assertJsonValidationErrors('unit');
        $this->postJson('/api/stock/items', ['name' => 'Beef', 'unit' => 'kg', 'client_uuid' => (string) Str::uuid()])->assertJsonValidationErrors('name');
        $this->postJson('/api/stock/items', ['name' => 'Gin', 'unit' => 'barrel', 'client_uuid' => (string) Str::uuid()])->assertJsonValidationErrors('unit');
        $this->postJson('/api/stock/items', ['name' => 'Salt', 'unit' => 'kg', 'min_level' => 'lots', 'client_uuid' => (string) Str::uuid()])->assertJsonValidationErrors('min_level');
    }

    // ── Recipes ──

    public function test_recipes_are_versioned_and_never_rewritten(): void
    {
        $first = RecipeVersion::where('item_id', $this->brochette->id)->sole();
        $this->assertTrue($this->brochette->fresh()->track_stock);
        $list = collect($this->getJson('/api/recipes')->assertOk()->json('items'));
        $line = $list->firstWhere('name', 'Brochette')['recipe']['lines'][0];
        $this->assertSame(['Beef', '200', 'g'], [$line['name'], $line['quantity'], $line['unit']]);
        $this->assertNull($list->firstWhere('name', 'Isombe')['recipe']);

        // Saving the same recipe again (even typed in other units) makes no new version.
        $this->recipe($this->brochette, [[$this->beef, '0.2', 'kg'], [$this->oil, '10', 'ml']])->assertOk()->assertJsonPath('recipe.version', 1);
        $this->recipe($this->brochette, [[$this->beef, '250', 'g'], [$this->oil, '10', 'ml']])->assertOk()->assertJsonPath('recipe.version', 2);
        $this->assertSame(['200.000'], $first->lines()->where('stock_item_id', $this->beef->id)->pluck('quantity')->all(), 'version 1 is untouched');
        $log = AuditLog::where('action', 'recipe.saved')->latest('id')->first();
        $this->assertSame(['Beef: 200 g', 'Cooking oil: 10 ml'], $log->before['lines']);
        $this->assertSame(['Beef: 250 g', 'Cooking oil: 10 ml'], $log->after['lines']);

        $this->getJson("/api/recipes/{$this->brochette->id}/versions")->assertOk()->assertJsonCount(2, 'versions')->assertJsonPath('versions.0.lines.0.quantity', '250');

        // Removing every line: the item no longer uses stock; history stays.
        $this->recipe($this->brochette, [])->assertOk()->assertJsonPath('recipe', null);
        $this->assertFalse($this->brochette->fresh()->track_stock);
        $this->assertSame(2, RecipeVersion::where('item_id', $this->brochette->id)->count());
    }

    public function test_recipes_refuse_duplicates_wrong_units_and_bad_quantities(): void
    {
        $this->recipe($this->isombe, [[$this->beef, '100', 'g'], [$this->beef, '50', 'g']])->assertJsonValidationErrors('lines.0.stock_item_id');
        $this->recipe($this->isombe, [[$this->beef, '100', 'ml']])->assertJsonValidationErrors('lines.0.unit');
        $this->recipe($this->isombe, [[$this->primusBottle, '0.5', 'pcs']])->assertJsonValidationErrors('lines.0.unit');
        $this->recipe($this->isombe, [[$this->beef, '0', 'g']])->assertJsonValidationErrors('lines.0.quantity');
        $this->recipe($this->isombe, [[$this->beef, '-5', 'g']])->assertJsonValidationErrors('lines.0.quantity');
        $this->assertNull($this->isombe->fresh()->recipe_version_id);
    }

    // ── Deduction on Send ──

    public function test_send_deducts_the_recipe_exactly_once_and_links_everything(): void
    {
        [$orderId, $line] = $this->sendBrochettes(5);

        $this->assertSame('9', $this->balance($this->beef), '5 × 200 g = 1 kg');
        $this->assertSame('4.95', $this->balance($this->oil), '5 × 10 ml = 50 ml');
        $sale = StockMovement::where('stock_item_id', $this->beef->id)->where('type', 'sale')->sole();
        $this->assertSame(['-1000.000', '-1000.000', '10000.000', '9000.000'], [$sale->quantity, $sale->balance_change, $sale->balance_before, $sale->balance_after]);
        $this->assertSame([$orderId, $line->id, $line->send_batch_id, $this->brochette->fresh()->recipe_version_id, $this->waiterUser->id],
            [$sale->order_id, $sale->order_item_id, $sale->send_batch_id, $sale->recipe_version_id, $sale->user_id]);
        $this->assertSame(now()->setTimezone('Africa/Kigali')->subHours(5)->toDateString(), $sale->business_date->toDateString());

        // Billing, paying and printing the receipt take nothing more.
        $this->actingAs($this->cashier);
        $this->openShift($this->cashier);
        $bill = $this->billOrder($orderId)->assertCreated()->json('bills.0');
        $this->pay($bill['id'], 'cash', $bill['total'], ['tendered' => $bill['total']])->assertCreated();
        $this->assertSame(2, StockMovement::where('type', 'sale')->count());
        $this->assertSame('9', $this->balance($this->beef));
    }

    public function test_a_repeated_send_never_deducts_twice(): void
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->primus, 3)->assertSuccessful();
        $uuid = (string) Str::uuid();
        $this->send($orderId, $uuid)->assertCreated();
        $this->send($orderId, $uuid)->assertOk(); // the same request again (lost answer, double tap)
        $this->send($orderId)->assertStatus(409); // a new Send with nothing new

        $this->assertSame('45', $this->balance($this->primusBottle));
        $this->assertSame(1, StockMovement::where('type', 'sale')->count());

        // The database refuses a second movement from the same source, whatever the code does.
        $sale = StockMovement::where('type', 'sale')->sole();
        $this->expectException(QueryException::class);
        DB::table('stock_movements')->insert([...collect($sale->getAttributes())->except(['id', 'created_at'])->all()]);
    }

    public function test_items_without_a_recipe_use_no_stock(): void
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->isombe, 2)->assertSuccessful();
        $this->addLine($orderId, $this->cake, 1)->assertSuccessful();
        $this->send($orderId)->assertCreated();

        $this->assertSame(0, StockMovement::where('type', 'sale')->count());
    }

    public function test_a_send_after_a_recipe_change_uses_the_new_recipe_and_old_sends_keep_theirs(): void
    {
        $this->sendBrochettes(1);
        $this->actingAs($this->storekeeper);
        $this->recipe($this->brochette, [[$this->beef, '250', 'g']])->assertOk();
        $this->actingAs($this->waiterUser);
        $orderId = $this->openOrder($this->waiterUser, $this->t2 = tap($this->t2, fn ($t) => $this->assign($this->waiterUser, $t)));
        $this->addLine($orderId, $this->brochette, 1)->assertSuccessful();
        $this->send($orderId)->assertCreated();

        $sales = StockMovement::where('stock_item_id', $this->beef->id)->where('type', 'sale')->orderBy('id')->get();
        $this->assertSame(['-200.000', '-250.000'], $sales->pluck('quantity')->all());
        $this->assertNotSame($sales[0]->recipe_version_id, $sales[1]->recipe_version_id);
        $this->assertSame(1, StockMovement::where('stock_item_id', $this->oil->id)->where('type', 'sale')->count(), 'the new recipe has no oil');
    }

    // ── Voids ──

    public function test_a_partial_void_back_to_stock_restores_exactly_what_the_line_took(): void
    {
        [$orderId, $line] = $this->sendBrochettes(5);
        // The recipe changes afterwards: the void must still give back 200 g per unit, as taken.
        $this->actingAs($this->storekeeper)->recipe($this->brochette, [[$this->beef, '300', 'g']])->assertOk();

        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 2, ['disposition' => 'return_to_stock'])->assertCreated();

        $this->assertSame('9.4', $this->balance($this->beef), '1 000 g taken, 400 g back: 600 g used');
        $back = StockMovement::where('stock_item_id', $this->beef->id)->where('type', 'void_return')->sole();
        $this->assertSame(['400.000', '400.000', $this->supervisor->id], [$back->quantity, $back->balance_change, $back->user_id]);
        $this->assertNotNull($back->order_item_void_id);
        $this->assertSame('-1000.000', StockMovement::where('type', 'sale')->where('stock_item_id', $this->beef->id)->value('quantity'), 'the sale is never rewritten');
    }

    public function test_a_void_recorded_as_waste_keeps_the_stock_out_and_says_so(): void
    {
        [$orderId, $line] = $this->sendBrochettes(5);

        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 2, ['disposition' => 'waste', 'void_reason_id' => $this->spilled->id, 'note' => 'Dropped'])->assertCreated();

        $this->assertSame('9', $this->balance($this->beef), 'nothing comes back');
        $waste = StockMovement::where('stock_item_id', $this->beef->id)->where('type', 'waste')->sole();
        $this->assertSame(['-400.000', '0.000', $this->supervisor->id], [$waste->quantity, $waste->balance_change, $waste->user_id]);
        $this->assertStringContainsString('Spilled', $waste->reason);
        $this->assertStringContainsString('Dropped', $waste->reason);

        // The remaining 3 units: 1 back, then the last 2 can no longer exceed what was taken.
        $this->voidLine($orderId, $line->id, 1)->assertCreated();
        $this->voidLine($orderId, $line->id, 3)->assertUnprocessable();
        $this->voidLine($orderId, $line->id, 2, ['disposition' => 'waste'])->assertCreated();
        $given = StockMovement::where('stock_item_id', $this->beef->id)->whereNotNull('order_item_void_id')->get()->sum(fn ($m) => abs(Qty::fromDb($m->quantity)));
        $this->assertSame(Qty::parse('1000', 'g'), $given, 'never more than the 1 000 g the line took');
        $this->assertSame('9.2', $this->balance($this->beef), 'only the unit sent back to stock returned');
    }

    public function test_an_item_added_in_an_amendment_uses_stock_and_its_removal_can_return_it(): void
    {
        $orderId = $this->sentOrder(); // 2 Brochette + 3 Primus + 1 Cake
        $this->actingAs($this->cashier);
        $this->openShift($this->cashier);
        $bill = $this->billOrder($orderId)->json('bills.0');
        $this->pay($bill['id'], 'cash', $bill['total'], ['tendered' => $bill['total']])->assertCreated();
        $this->assertSame('45', $this->balance($this->primusBottle));

        $this->actingAs($this->supervisor);
        $amendment = $this->postJson("/api/bills/{$bill['id']}/amend", ['reason' => 'Two more beers were served', 'client_uuid' => (string) Str::uuid()])->assertCreated()->json('id');
        $this->postJson("/api/amendments/{$amendment}/items", ['item_id' => $this->primus->id, 'qty' => 2, 'client_uuid' => (string) Str::uuid()])->assertOk();

        $this->assertSame('43', $this->balance($this->primusBottle));
        $this->assertSame(2, StockMovement::where('stock_item_id', $this->primusBottle->id)->where('type', 'sale')->count());
    }

    // ── Manual movements ──

    public function test_receiving_adjusting_and_wasting_record_who_why_and_the_before_and_after(): void
    {
        $this->move($this->beef, 'receive', '2500', 'g', ['reference' => 'Delivery 114'])->assertCreated()
            ->assertJsonPath('item.balance', '12.5')->assertJsonPath('movement.entered', '2500 g')->assertJsonPath('movement.reference', 'Delivery 114');
        $this->move($this->beef, 'adjust', '-0.5', 'kg')->assertJsonValidationErrors('reason');
        $this->move($this->beef, 'adjust', '-0.5', 'kg', ['reason' => 'Trimmed fat'])->assertCreated()->assertJsonPath('movement.balance_after', '12');
        $this->move($this->oil, 'waste', '250', 'ml', ['reason' => 'Burnt'])->assertCreated()->assertJsonPath('item.balance', '4.75');
        $this->move($this->oil, 'waste', '-1', 'l', ['reason' => 'Burnt'])->assertJsonValidationErrors('quantity');
        $this->move($this->oil, 'receive', '0', 'l')->assertJsonValidationErrors('quantity');
        $this->move($this->oil, 'receive', '1', 'kg')->assertJsonValidationErrors('unit');

        $adjust = StockMovement::where('type', 'adjust')->sole();
        $this->assertSame(['-500.000', '12500.000', '12000.000', 'Trimmed fat', $this->storekeeper->id],
            [$adjust->quantity, $adjust->balance_before, $adjust->balance_after, $adjust->reason, $this->storekeeper->id]);
        $log = AuditLog::where('action', 'stock.adjust')->sole();
        $this->assertSame(['12.5', '12'], [$log->before['balance'], $log->after['balance']]);
    }

    public function test_a_physical_count_posts_the_variance_and_refuses_a_level_that_moved_meanwhile(): void
    {
        $seen = $this->beef->fresh()->balance;
        $this->sendBrochettes(1); // 200 g leave while the count is being typed
        $this->actingAs($this->storekeeper);
        $this->move($this->beef, 'count', '9.5', 'kg', ['reason' => 'Weekly count', 'seen_balance' => $seen])->assertStatus(409)->assertJsonPath('code', 'stock_changed');

        $this->move($this->beef, 'count', '9.5', 'kg', ['reason' => 'Weekly count', 'seen_balance' => $this->beef->fresh()->balance])->assertCreated()
            ->assertJsonPath('movement.quantity', '-0.3')->assertJsonPath('item.balance', '9.5');
        $this->move($this->beef, 'count', '9.5', 'kg')->assertJsonValidationErrors('reason');
        $this->move($this->beef, 'opening', '1', 'kg')->assertStatus(409)->assertJsonPath('code', 'stock_already_counted');
    }

    public function test_a_retried_entry_is_recorded_once(): void
    {
        $uuid = (string) Str::uuid();
        $this->move($this->beef, 'receive', '1', 'kg', ['client_uuid' => $uuid])->assertCreated();
        $this->move($this->beef, 'receive', '1', 'kg', ['client_uuid' => $uuid])->assertCreated();
        $this->assertSame('11', $this->balance($this->beef));
        $this->move($this->oil, 'receive', '1', 'l', ['client_uuid' => $uuid])->assertStatus(409);
    }

    // ── Permissions ──

    public function test_each_stock_action_needs_its_own_permission(): void
    {
        $viewer = $this->userWith(['stock.view'], 'Viewer');
        $receiver = $this->userWith(['stock.receive'], 'Receiver');
        $this->actingAs($viewer)->getJson('/api/stock')->assertOk();
        $this->getJson('/api/stock/movements')->assertOk();
        $this->getJson('/api/stock/report?from=2026-01-01&to=2026-12-31')->assertForbidden();
        $this->postJson('/api/stock/items', ['name' => 'X', 'unit' => 'kg', 'client_uuid' => (string) Str::uuid()])->assertForbidden();
        $this->recipe($this->isombe, [])->assertForbidden();
        $this->move($this->beef, 'receive', '1')->assertForbidden();

        $this->actingAs($receiver);
        $this->move($this->beef, 'receive', '1')->assertCreated();
        $this->move($this->beef, 'adjust', '1', null, ['reason' => 'Found more'])->assertForbidden();
        $this->move($this->beef, 'count', '1', null, ['reason' => 'Count'])->assertForbidden();
        $this->actingAs($this->waiterUser)->getJson('/api/stock')->assertForbidden();
        $this->assertSame('11', $this->balance($this->beef));
    }

    // ── Ledger integrity and report ──

    public function test_balances_always_reconcile_with_the_ledger_and_history_cannot_be_changed(): void
    {
        [$orderId, $line] = $this->sendBrochettes(4);
        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 1)->assertCreated();
        $this->voidLine($orderId, $line->id, 1, ['disposition' => 'waste'])->assertCreated();
        $this->actingAs($this->storekeeper);
        $this->move($this->beef, 'receive', '3', 'kg')->assertCreated();
        $this->move($this->beef, 'count', '12', 'kg', ['reason' => 'Count'])->assertCreated();

        $this->assertSame([], StockLedger::mismatches());
        foreach (StockItem::all() as $item) {
            $sum = StockMovement::where('stock_item_id', $item->id)->get()->sum(fn ($m) => Qty::fromDb($m->balance_change));
            $this->assertSame($sum, $item->balanceMilli(), "{$item->name}: balance = sum of movements");
        }

        // Someone edits a balance behind the system's back: the check names it.
        DB::table('stock_items')->where('id', $this->oil->id)->update(['balance' => '1.000']);
        $this->assertSame([$this->oil->id], array_column(StockLedger::mismatches(), 'id'));
        $this->artisan('stock:check')->assertFailed();

        $movement = StockMovement::first();
        $this->expectException(LogicException::class);
        $movement->update(['quantity' => '0']);
    }

    public function test_the_ledger_check_command_passes_on_a_sound_ledger(): void
    {
        $this->sendBrochettes(2);
        $this->artisan('stock:check')->assertSuccessful();
    }

    public function test_the_report_adds_up_each_kind_of_movement_by_business_date(): void
    {
        [$orderId, $line] = $this->sendBrochettes(5);
        $this->actingAs($this->supervisor)->voidLine($orderId, $line->id, 1)->assertCreated();
        $this->voidLine($orderId, $line->id, 2, ['disposition' => 'waste'])->assertCreated();
        $this->actingAs($this->storekeeper);
        $this->move($this->beef, 'receive', '2', 'kg')->assertCreated();
        $this->move($this->beef, 'waste', '100', 'g', ['reason' => 'Spoiled'])->assertCreated();
        $this->move($this->beef, 'count', '10.5', 'kg', ['reason' => 'Count'])->assertCreated();
        $today = StockMovement::latest('id')->first()->business_date->toDateString();

        $row = collect($this->getJson("/api/stock/report?from={$today}&to={$today}")->assertOk()->assertJsonPath('mismatches', [])->json('items'))->firstWhere('name', 'Beef');
        $this->assertEquals([
            'sent' => '1', 'returned' => '0.2', 'wasted_after_send' => '0.4', 'consumed' => '0.4', 'wasted' => '0.5', 'received' => '2', 'adjusted' => '0',
            'count_variance' => '9.4', // opening +10 kg, then the count found 0.6 kg less than the ledger
            'balance' => '10.5',
        ], array_intersect_key($row, array_flip(['sent', 'returned', 'wasted_after_send', 'consumed', 'wasted', 'received', 'adjusted', 'count_variance', 'balance'])));

        $other = collect($this->getJson('/api/stock/report?from=2020-01-01&to=2020-01-31')->json('items'))->firstWhere('name', 'Beef');
        $this->assertSame(['0', false], [$other['sent'], $other['moved']]);
        $this->getJson("/api/stock/movements?stock_item_id={$this->beef->id}&type=waste")->assertOk()->assertJsonCount(2, 'data');
    }
}
