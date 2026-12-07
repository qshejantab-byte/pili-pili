<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Item;
use App\Models\Menu;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\StockItem;
use App\Models\User;
use App\Support\Qty;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Families and products (2026-12-07): an item sold as it is carries its own stock; dishes have none. */
class ProductStockTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->boss = $this->owner();
    }

    private function newProduct(array $stock, array $extra = []): TestResponse
    {
        return $this->actingAs($this->boss)->postJson('/api/items', [
            'category_id' => $this->primus->category_id, 'department_id' => $this->primus->department_id,
            'name' => 'Fanta', 'base_price' => 800, 'stock' => $stock, ...$extra,
        ]);
    }

    private function balance(Item $item): string
    {
        $stock = $item->fresh()->stockItem;

        return Qty::format($stock->balanceMilli(), $stock->unit);
    }

    public function test_a_family_needs_no_menu(): void
    {
        $this->actingAs($this->boss);
        $id = $this->postJson('/api/categories', ['name' => 'Juices'])->assertCreated()->json('id');

        $this->assertSame(Menu::defaultId(), Category::find($id)->menu_id);
        $this->postJson('/api/categories', ['name' => 'juices'])->assertJsonValidationErrors('name');
    }

    public function test_the_migration_moves_every_family_into_one_menu_and_deletes_nothing(): void
    {
        $first = Menu::orderBy('sort_order')->orderBy('id')->first();
        $bottle = StockItem::create(['name' => 'Primus bottle', 'unit' => 'bottle', 'created_by' => $this->boss->id]);
        $this->actingAs($this->boss)->putJson("/api/recipes/{$this->primus->id}", ['lines' => [['stock_item_id' => $bottle->id, 'quantity' => '1', 'unit' => 'bottle']]])->assertOk();
        $night = Menu::create(['name' => 'Night', 'sort_order' => 9, 'active' => false]);
        Category::create(['menu_id' => $night->id, 'name' => $this->primus->category->name]); // same name, switched-off menu
        $migration = require database_path('migrations/2026_12_08_100000_families_and_product_stock.php');
        $migration->down();
        $migration->up();

        $this->assertSame([$first->id], Category::pluck('menu_id')->unique()->values()->all());
        $copy = Category::where('name', "{$this->primus->category->name} (Night)")->sole();
        $this->assertFalse($copy->active);
        $this->assertFalse($night->fresh()->active);
        $this->assertSame(3, Menu::count(), 'menus are switched off, never deleted');
        $this->assertSame($bottle->id, $this->primus->fresh()->stock_item_id, 'an item selling 1 bottle is linked to that bottle');
    }

    public function test_a_product_is_created_with_its_quantity_and_shows_it_in_the_list(): void
    {
        $id = $this->newProduct(['track' => true, 'unit' => 'bottle', 'quantity' => '24', 'min_level' => '6'])->assertCreated()->json('id');
        $item = Item::findOrFail($id);

        $this->assertTrue($item->track_stock);
        $this->assertSame('Fanta', $item->stockItem->name);
        $this->assertSame('24', $this->balance($item));
        $this->assertSame(1, AuditLog::where('action', 'item.stock_on')->where('entity_id', $id)->count());

        $tree = collect($this->getJson('/api/menu')->json('data.*.categories.*.items'))->flatten(1)->firstWhere('id', $id);
        $this->assertSame(['per_sale' => '1', 'unit' => 'bottle', 'balance' => '24', 'status' => 'ok', 'min_level' => '6'], $tree['stock']);
    }

    public function test_a_refused_stock_part_creates_nothing(): void
    {
        $this->newProduct(['track' => true, 'unit' => 'bottle', 'quantity' => 'lots'])->assertJsonValidationErrors('stock.quantity');
        $this->newProduct(['track' => true, 'unit' => 'barrel'])->assertJsonValidationErrors('stock.unit');

        $this->assertFalse(Item::where('name', 'Fanta')->exists());
        $this->assertSame(0, StockItem::where('name', 'Fanta')->count());
    }

    public function test_sending_and_voiding_a_product_moves_its_quantity(): void
    {
        $id = $this->newProduct(['track' => true, 'unit' => 'bottle', 'quantity' => '24'])->json('id');
        $fanta = Item::findOrFail($id);

        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $fanta, 3)->assertSuccessful();
        $this->send($orderId)->assertCreated();
        $this->assertSame('21', $this->balance($fanta));

        $line = OrderItem::where('order_id', $orderId)->where('item_id', $id)->sole();
        $this->actingAs($this->supervisor);
        $this->assertTrue(collect($this->getJson("/api/orders/{$orderId}")->json('lines'))->firstWhere('id', $line->id)['has_stock'], 'the void screen asks where the goods go');
        $this->voidLine($orderId, $line->id, 1, ['disposition' => null])->assertJsonValidationErrors('disposition');
        $this->voidLine($orderId, $line->id, 1)->assertCreated(); // back to stock
        $this->assertSame('22', $this->balance($fanta));
        $this->voidLine($orderId, $line->id, 1, ['disposition' => 'waste'])->assertCreated();
        $this->assertSame('22', $this->balance($fanta), 'a wasted bottle had already left the stock');
    }

    public function test_turning_stock_off_keeps_the_history_and_sends_take_nothing(): void
    {
        $id = $this->newProduct(['track' => true, 'unit' => 'bottle', 'quantity' => '24'])->json('id');
        $this->patchJson("/api/items/{$id}", ['stock' => ['track' => false]])->assertOk();
        $fanta = Item::findOrFail($id);
        $this->assertFalse($fanta->track_stock);
        $this->assertFalse($fanta->stockItem->active);

        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $fanta, 2);
        $this->send($orderId)->assertCreated();
        $this->assertSame('24', $this->balance($fanta));

        // On again: the same stock line continues; its unit is locked by its history.
        $this->actingAs($this->boss)->patchJson("/api/items/{$id}", ['stock' => ['track' => true, 'unit' => 'pcs']])->assertJsonValidationErrors('stock.unit');
        $this->patchJson("/api/items/{$id}", ['stock' => ['track' => true, 'quantity' => '99']])->assertOk();
        $this->assertSame('24', $this->balance($fanta), 'the opening quantity is only taken once');
        $this->assertSame(1, StockItem::where('name', 'like', 'Fanta%')->count());
    }

    public function test_any_unit_can_be_counted_and_each_sale_takes_its_own_amount(): void
    {
        $can = Item::findOrFail($this->newProduct(['track' => true, 'unit' => 'can', 'quantity' => '24'], ['name' => 'Coca-Cola can'])->assertCreated()->json('id'));
        $chips = Item::findOrFail($this->newProduct(['track' => true, 'unit' => 'kg', 'per_sale' => '0,25', 'quantity' => '10'], ['name' => 'Chips'])->assertCreated()->json('id'));
        $this->newProduct(['track' => true, 'unit' => 'kg', 'per_sale' => '0'], ['name' => 'Bad'])->assertJsonValidationErrors('stock.per_sale');

        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $can, 2);
        $this->addLine($orderId, $chips, 3);
        $this->send($orderId)->assertCreated();

        $this->assertSame('22', $this->balance($can));
        $this->assertSame('9.25', $this->balance($chips), '3 sold × 0.25 kg');
        $listed = collect($this->actingAs($this->boss)->getJson('/api/menu')->json('data.*.categories.*.items'))->flatten(1)->firstWhere('id', $chips->id);
        $this->assertSame(['per_sale' => '0.25', 'unit' => 'kg'], ['per_sale' => $listed['stock']['per_sale'], 'unit' => $listed['stock']['unit']]);
    }

    public function test_a_note_for_the_whole_send_is_kept_and_printed_on_every_ticket(): void
    {
        $orderId = $this->openOrder($this->waiterUser, $this->t1);
        $this->addLine($orderId, $this->brochette, 1);
        $this->addLine($orderId, $this->primus, 1);
        $this->postJson("/api/orders/{$orderId}/send", ['client_uuid' => (string) Str::uuid(), 'note' => ' Serve together '])
            ->assertCreated()->assertJsonPath('order.batches.0.note', 'Serve together');

        $notes = PrintJob::where('order_id', $orderId)->get()->map(fn ($job) => $job->payload['note']);
        $this->assertGreaterThanOrEqual(2, $notes->count(), 'kitchen and bar tickets');
        $this->assertSame(['Serve together'], $notes->unique()->values()->all());
    }

    public function test_the_stock_part_needs_stock_manage_and_renames_follow_the_item(): void
    {
        $menuOnly = $this->userWith(['menu.manage', 'prices.manage'], 'Menu editor');
        $id = $this->newProduct(['track' => true, 'unit' => 'bottle'])->json('id');

        $this->actingAs($menuOnly)->patchJson("/api/items/{$id}", ['stock' => ['track' => false]])->assertForbidden();
        $this->patchJson("/api/items/{$id}", ['name' => 'Fanta Orange'])->assertOk();
        $this->assertSame('Fanta Orange', Item::find($id)->stockItem->name);
    }
}
