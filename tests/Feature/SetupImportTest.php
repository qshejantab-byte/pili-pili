<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Item;
use App\Models\Menu;
use App\Models\StockItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Phase 9: first set-up from the PILI CSV templates: checked row by row, all or nothing, never overwriting. */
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

    private function upload(string $kind, string $csv, string $mode = 'import'): TestResponse
    {
        return $this->post("/api/setup-import/{$kind}", ['mode' => $mode, 'file' => UploadedFile::fake()->createWithContent("{$kind}.csv", $csv)], ['Accept' => 'application/json']);
    }

    private function template(string $name): string
    {
        return file_get_contents(public_path("templates/pili-{$name}.csv"));
    }

    public function test_the_three_templates_import_in_order_on_a_clean_venue(): void
    {
        $check = $this->upload('menu', $this->template('menu'), 'check')->assertOk()->assertJsonPath('valid', true)->assertJsonPath('rows', 5);
        $this->assertCount(2, $check->json('warnings'), 'Kitchen and Bar are new departments without a printer');
        $this->assertSame(0, Item::count(), 'checking creates nothing');

        $this->upload('menu', $this->template('menu'))->assertOk()->assertJsonPath('imported', true);
        $this->assertSame(['Drinks', 'Food'], Menu::orderBy('name')->pluck('name')->all());
        $this->assertSame(5, Item::count());
        $this->assertSame(3500, Item::where('name', 'Beef brochette')->value('base_price'));
        $this->assertNull(Department::where('name', 'Kitchen')->value('printer_id'));

        $this->upload('stock', $this->template('stock'))->assertOk()->assertJsonPath('imported', true);
        $this->assertSame('10000.000', StockItem::where('name', 'Beef')->value('balance'));
        $this->assertSame('unknown', StockItem::where('name', 'Salt')->first()->status());

        $this->upload('recipes', $this->template('recipes'))->assertOk()->assertJsonPath('imported', true);
        $this->assertSame(3, Item::where('name', 'Beef brochette')->first()->recipe->lines()->count());
        $this->assertTrue(Item::where('name', 'Fanta')->value('track_stock'));
        $this->assertNotNull(AuditLog::where('action', 'setup.import_menu')->first());
    }

    public function test_one_bad_row_means_nothing_is_created_and_every_problem_is_listed(): void
    {
        $csv = "menu;category;item;department;price\nFood;Mains;Brochette;Kitchen;3 500\nFood;Mains;Brochette;Kitchen;3500\nFood;Mains;;Kitchen;abc\n";
        $res = $this->upload('menu', $csv)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('imported', false);
        $this->assertSame([[3, 'item'], [4, 'item'], [4, 'price']], array_map(fn ($e) => [$e['row'], $e['column']], $res->json('errors')));
        $this->assertSame(0, Item::count());
        $this->assertSame(0, Menu::count());

        $this->upload('menu', "name,price\nx,1\n")->assertJsonPath('errors.0.message', 'The first line must name the columns: menu, category, item, department, price.');
        $this->upload('stock', "name,unit,min_level,opening\nBeef,crate,,\nOil,l,-1,abc\n")->assertJsonPath('valid', false)->assertJsonCount(3, 'errors');
        $this->upload('recipes', "menu_item,stock_item,quantity,unit\nNothing,Beef,200,g\n")->assertJsonPath('errors.0.column', 'menu_item');
    }

    public function test_existing_records_are_never_overwritten(): void
    {
        $this->upload('menu', $this->template('menu'))->assertJsonPath('imported', true);
        $this->upload('menu', $this->template('menu'))->assertJsonPath('valid', false)->assertJsonCount(5, 'errors');
        $this->assertSame(5, Item::count());
        $this->upload('stock', $this->template('stock'))->assertJsonPath('imported', true);
        $this->upload('stock', $this->template('stock'))->assertJsonPath('valid', false);
        $this->assertSame(5, StockItem::count());
    }

    public function test_each_file_needs_its_permissions(): void
    {
        $this->actingAs($this->userWith(['menu.manage'], 'Menu only'));
        $this->upload('menu', $this->template('menu'))->assertForbidden();
        $this->upload('stock', $this->template('stock'))->assertForbidden();
        $this->actingAs($this->userWith(['stock.manage'], 'Stock only'));
        $this->upload('stock', $this->template('stock'))->assertOk();
        $this->upload('recipes', $this->template('recipes'))->assertForbidden();
    }
}
