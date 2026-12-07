<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Department;
use App\Models\Item;
use App\Models\Menu;
use App\Models\StockItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** First set-up from the PILI products template (families, items, stock): checked row by row, all or nothing, never overwriting. */
class SetupImportTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedVenue();
        $this->boss = $this->owner();
        $this->actingAs($this->boss);
    }

    private function upload(string $csv, string $mode = 'import'): TestResponse
    {
        return $this->post('/api/setup-import/menu', ['mode' => $mode, 'file' => UploadedFile::fake()->createWithContent('products.csv', $csv)], ['Accept' => 'application/json']);
    }

    private function template(): string
    {
        return file_get_contents(public_path('templates/pili-menu.csv'));
    }

    public function test_the_template_imports_families_items_and_their_stock_on_a_clean_venue(): void
    {
        $check = $this->upload($this->template(), 'check')->assertOk()->assertJsonPath('valid', true)->assertJsonPath('rows', 5);
        $this->assertCount(3, $check->json('warnings'), 'Kitchen and Bar are new departments; Fanta is not counted yet');
        $this->assertSame(0, Item::count(), 'checking creates nothing');

        $this->upload($this->template())->assertOk()->assertJsonPath('imported', true);
        $this->assertSame(['Mains', 'Desserts', 'Beer', 'Soft drinks'], Category::orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(1, Menu::count());
        $this->assertSame(5, Item::count());
        $this->assertSame(3500, Item::where('name', 'Beef brochette')->value('base_price'));
        $this->assertNull(Department::where('name', 'Kitchen')->value('printer_id'));
        $this->assertFalse(Item::where('name', 'Isombe')->value('track_stock'), 'dishes have no stock');

        $primus = Item::where('name', 'Primus 72cl')->first();
        $this->assertTrue($primus->track_stock);
        $this->assertSame('48.000', $primus->stockItem->balance);
        $this->assertSame('unknown', Item::where('name', 'Fanta')->first()->stockItem->status());
        $this->assertNotNull(AuditLog::where('action', 'setup.import_menu')->first());
    }

    public function test_one_bad_row_means_nothing_is_created_and_every_problem_is_listed(): void
    {
        $csv = 'family;item;department;price;stock_unit;stock_quantity
Mains;Brochette;Kitchen;3 500;;
Mains;Brochette;Kitchen;3500;;
Mains;;Kitchen;abc;;
Beer;Primus;Bar;1500;barrel;
Beer;Mutzig;Bar;1500;bottle;many
';
        $res = $this->upload($csv)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('imported', false);
        $this->assertSame([[3, 'item'], [4, 'item'], [4, 'price'], [5, 'stock_unit'], [6, 'stock_quantity']], array_map(fn ($e) => [$e['row'], $e['column']], $res->json('errors')));
        $this->assertSame(0, Item::count());
        $this->assertSame(0, StockItem::count());

        $this->upload('name,price
x,1
')->assertJsonPath('errors.0.message', 'The first line must name the columns: family, item, department, price.');
    }

    public function test_existing_items_are_never_overwritten(): void
    {
        $this->upload($this->template())->assertJsonPath('imported', true);
        $this->upload($this->template())->assertJsonPath('valid', false)->assertJsonCount(5, 'errors');
        $this->assertSame(5, Item::count());
        $this->assertSame(2, StockItem::count());
    }

    public function test_the_import_needs_menu_prices_and_stock_permissions(): void
    {
        $this->actingAs($this->userWith(['menu.manage', 'prices.manage'], 'No stock'));
        $this->upload($this->template())->assertForbidden();
        $this->actingAs($this->userWith(['menu.manage', 'prices.manage', 'stock.manage'], 'Set-up'));
        $this->upload($this->template(), 'check')->assertOk();
    }
}
