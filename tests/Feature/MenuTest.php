<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Department;
use App\Models\Item;
use App\Models\Menu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 1 "done when": the full menu can be entered, with price changes kept under prices.manage. */
class MenuTest extends TestCase
{
    use RefreshDatabase;

    private Department $kitchen;

    private Category $mains;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedVenue();
        $this->kitchen = Department::create(['name' => 'Kitchen']);
        $this->mains = Category::create(['menu_id' => Menu::create(['name' => 'Food'])->id, 'name' => 'Mains']);
    }

    public function test_owner_enters_a_full_menu_and_reads_it_back_in_order(): void
    {
        $this->actingAs($this->owner());

        $bar = $this->postJson('/api/departments', ['name' => 'Bar'])->assertCreated()->json('id');
        $drinks = $this->postJson('/api/menus', ['name' => 'Drinks'])->assertCreated()->json('id');
        $beer = $this->postJson('/api/categories', ['menu_id' => $drinks, 'name' => 'Beer'])->assertCreated()->json('id');
        $soft = $this->postJson('/api/categories', ['menu_id' => $drinks, 'name' => 'Soft drinks'])->assertCreated()->json('id');

        $primus = $this->postJson('/api/items', [
            'category_id' => $beer, 'department_id' => $bar, 'name' => 'Primus 72cl', 'base_price' => 1500, 'track_stock' => true,
        ])->assertCreated()->assertJsonPath('base_price', 1500)->assertJsonPath('active', true)->json('id');
        $mutzig = $this->postJson('/api/items', ['category_id' => $beer, 'department_id' => $bar, 'name' => 'Mützig', 'base_price' => 1800])
            ->assertCreated()->json('id');
        $this->postJson('/api/items', ['category_id' => $soft, 'department_id' => $bar, 'name' => 'Fanta', 'base_price' => 800])->assertCreated();

        $this->putJson("/api/categories/{$beer}/items/order", ['ids' => [$mutzig, $primus]])->assertOk();
        $this->putJson("/api/menus/{$drinks}/categories/order", ['ids' => [$soft, $beer]])->assertOk();

        $tree = $this->getJson('/api/menu')->assertOk();
        $this->assertSame(['Food', 'Drinks'], $tree->json('data.*.name'));
        $this->assertSame(['Soft drinks', 'Beer'], $tree->json('data.1.categories.*.name'));
        $this->assertSame(['Mützig', 'Primus 72cl'], $tree->json('data.1.categories.1.items.*.name'));
        $this->assertSame(1, AuditLog::where('action', 'item.created')->where('entity_id', $primus)->count());
    }

    public function test_item_prices_are_whole_non_negative_amounts(): void
    {
        $this->actingAs($this->owner());
        $base = ['category_id' => $this->mains->id, 'department_id' => $this->kitchen->id, 'name' => 'Brochette'];

        $this->postJson('/api/items', [...$base, 'base_price' => -1])->assertJsonValidationErrors('base_price');
        $this->postJson('/api/items', [...$base, 'base_price' => 1500.5])->assertJsonValidationErrors('base_price');
        $this->postJson('/api/items', [...$base, 'base_price' => Item::MAX_PRICE + 1])->assertJsonValidationErrors('base_price');
        $this->postJson('/api/items', [...$base, 'base_price' => 'free'])->assertJsonValidationErrors('base_price');
        $this->postJson('/api/items', [...$base, 'base_price' => 0])->assertCreated();
        $this->assertDatabaseCount('items', 1);
    }

    public function test_item_names_are_unique_within_a_category_only(): void
    {
        $this->actingAs($this->owner());
        $sides = $this->postJson('/api/categories', ['menu_id' => $this->mains->menu_id, 'name' => 'Sides'])->json('id');
        $item = ['department_id' => $this->kitchen->id, 'name' => 'Chips', 'base_price' => 1000];

        $this->postJson('/api/items', [...$item, 'category_id' => $this->mains->id])->assertCreated();
        $this->postJson('/api/items', [...$item, 'category_id' => $this->mains->id])->assertJsonValidationErrors('name');
        $this->postJson('/api/items', [...$item, 'category_id' => $sides])->assertCreated();
        $this->postJson('/api/categories', ['menu_id' => $this->mains->menu_id, 'name' => 'Sides'])->assertJsonValidationErrors('name');
    }

    public function test_menu_editor_without_price_permission_cannot_set_prices(): void
    {
        $item = $this->item();
        $editor = $this->userWith(['menu.manage'], 'Menu editor');

        $this->actingAs($editor)->patchJson("/api/items/{$item->id}", ['name' => 'Grilled fish'])->assertOk();
        $this->patchJson("/api/items/{$item->id}", ['base_price' => 1])->assertForbidden();
        $this->patchJson("/api/items/{$item->id}", ['name' => 'Fish', 'base_price' => 1])->assertForbidden();
        $this->postJson('/api/items', [
            'category_id' => $this->mains->id, 'department_id' => $this->kitchen->id, 'name' => 'New', 'base_price' => 5,
        ])->assertForbidden();

        // Sending the unchanged price with other edits is fine (the edit form sends every field).
        $this->patchJson("/api/items/{$item->id}", ['name' => 'Tilapia', 'base_price' => 6000])->assertOk();

        $this->assertDatabaseHas('items', ['id' => $item->id, 'name' => 'Tilapia', 'base_price' => 6000]);
        $this->assertDatabaseHas('audit_log', ['action' => 'access.denied', 'user_id' => $editor->id]);
    }

    public function test_price_manager_can_change_prices_but_not_the_menu(): void
    {
        $item = $this->item();
        $pricer = $this->userWith(['prices.manage'], 'Pricer');

        $this->actingAs($pricer)->getJson('/api/menu')->assertOk();
        $this->patchJson("/api/items/{$item->id}", ['base_price' => 6500])->assertOk()->assertJsonPath('base_price', 6500);
        $this->patchJson("/api/items/{$item->id}", ['name' => 'Renamed'])->assertForbidden();
        $this->patchJson("/api/items/{$item->id}", ['active' => false])->assertForbidden();
        $this->deleteJson("/api/items/{$item->id}")->assertForbidden();
        $this->postJson('/api/menus', ['name' => 'Brunch'])->assertForbidden();

        $log = AuditLog::where('action', 'item.updated')->latest('id')->first();
        $this->assertSame(['base_price' => 6000], $log->before);
        $this->assertSame(['base_price' => 6500], $log->after);
        $this->assertSame($pricer->id, $log->user_id);
    }

    public function test_records_in_use_cannot_be_deleted(): void
    {
        $item = $this->item();
        $this->actingAs($this->owner());

        $this->deleteJson("/api/categories/{$this->mains->id}")->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->deleteJson("/api/menus/{$this->mains->menu_id}")->assertStatus(409);
        $this->deleteJson("/api/departments/{$this->kitchen->id}")->assertStatus(409);

        $this->deleteJson("/api/items/{$item->id}")->assertNoContent();
        $this->deleteJson("/api/categories/{$this->mains->id}")->assertNoContent();
        $this->deleteJson("/api/menus/{$this->mains->menu_id}")->assertNoContent();
        $this->deleteJson("/api/departments/{$this->kitchen->id}")->assertNoContent();
        $this->assertSame(4, AuditLog::where('action', 'like', '%.deleted')->count());
    }

    public function test_moving_an_item_to_another_category_puts_it_last_there(): void
    {
        $this->actingAs($this->owner());
        $sides = Category::create(['menu_id' => $this->mains->menu_id, 'name' => 'Sides']);
        Item::create(['category_id' => $sides->id, 'department_id' => $this->kitchen->id, 'name' => 'Rice', 'base_price' => 500, 'sort_order' => 4]);
        $item = $this->item();

        $this->patchJson("/api/items/{$item->id}", ['category_id' => $sides->id])->assertOk()->assertJsonPath('sort_order', 5);
        $this->patchJson('/api/items/999999', ['name' => 'Ghost'])->assertNotFound();
    }

    private function item(): Item
    {
        return Item::create([
            'category_id' => $this->mains->id, 'department_id' => $this->kitchen->id, 'name' => 'Fish', 'base_price' => 6000,
        ]);
    }
}
