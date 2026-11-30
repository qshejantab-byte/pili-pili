<?php

namespace Tests\Support;

use App\Models\Category;
use App\Models\Department;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Printer;
use App\Models\TableAssignment;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * A small venue: Kitchen and Pastry print on the kitchen printer (backup: spare), Bar on the bar printer.
 */
trait ServiceFixtures
{
    protected Printer $kitchenPrinter;

    protected Printer $barPrinter;

    protected Printer $sparePrinter;

    protected Department $kitchen;

    protected Department $pastry;

    protected Department $bar;

    protected Item $brochette;

    protected Item $isombe;

    protected Item $cake;

    protected Item $primus;

    protected DiningTable $t1;

    protected DiningTable $t2;

    /** Base permissions of a waiter in these tests. */
    protected const WAITER = ['tables.view_assigned', 'orders.create', 'orders.edit_draft', 'orders.void_draft', 'orders.send'];

    protected function seedService(): void
    {
        $this->seedVenue();

        $this->sparePrinter = Printer::create(['name' => 'Spare', 'ip' => '10.0.0.9', 'paper_mm' => 80]);
        $this->kitchenPrinter = Printer::create(['name' => 'Kitchen printer', 'ip' => '10.0.0.1', 'paper_mm' => 80, 'fallback_printer_id' => $this->sparePrinter->id]);
        $this->barPrinter = Printer::create(['name' => 'Bar printer', 'ip' => '10.0.0.2', 'paper_mm' => 58]);

        $this->kitchen = Department::create(['name' => 'Kitchen', 'printer_id' => $this->kitchenPrinter->id]);
        $this->pastry = Department::create(['name' => 'Pastry', 'printer_id' => $this->kitchenPrinter->id]);
        $this->bar = Department::create(['name' => 'Bar', 'printer_id' => $this->barPrinter->id]);

        $food = Menu::create(['name' => 'Food']);
        $mains = Category::create(['menu_id' => $food->id, 'name' => 'Mains']);
        $desserts = Category::create(['menu_id' => $food->id, 'name' => 'Desserts']);
        $beer = Category::create(['menu_id' => Menu::create(['name' => 'Drinks'])->id, 'name' => 'Beer']);

        $this->brochette = Item::create(['category_id' => $mains->id, 'department_id' => $this->kitchen->id, 'name' => 'Brochette', 'base_price' => 3500]);
        $this->isombe = Item::create(['category_id' => $mains->id, 'department_id' => $this->kitchen->id, 'name' => 'Isombe', 'base_price' => 2500]);
        $this->cake = Item::create(['category_id' => $desserts->id, 'department_id' => $this->pastry->id, 'name' => 'Cake', 'base_price' => 2000]);
        $this->primus = Item::create(['category_id' => $beer->id, 'department_id' => $this->bar->id, 'name' => 'Primus', 'base_price' => 1500]);

        $this->t1 = DiningTable::create(['name' => 'T1', 'area' => 'Terrace']);
        $this->t2 = DiningTable::create(['name' => 'T2', 'area' => 'Terrace']);
    }

    /** @param list<string> $extra */
    protected function waiter(array $extra = [], ?DiningTable $table = null): User
    {
        $permissions = array_values(array_unique([...self::WAITER, ...$extra]));
        sort($permissions);
        $user = $this->userWith($permissions, 'Waiter '.substr(md5(implode(',', $permissions)), 0, 8));

        if ($table) {
            $this->assign($user, $table);
        }

        return $user;
    }

    protected function assign(User $user, DiningTable $table): void
    {
        TableAssignment::create([
            'dining_table_id' => $table->id, 'user_id' => $user->id, 'assigned_by' => $user->id, 'started_at' => now(),
        ]);
    }

    protected function openOrder(User $user, DiningTable $table): int
    {
        return $this->actingAs($user)->postJson("/api/tables/{$table->id}/order")->assertSuccessful()->json('id');
    }

    /** @param array<string, mixed> $extra */
    protected function addLine(int $orderId, Item $item, int $qty = 1, array $extra = []): TestResponse
    {
        return $this->postJson("/api/orders/{$orderId}/items", [
            'item_id' => $item->id, 'qty' => $qty, 'client_uuid' => (string) Str::uuid(), ...$extra,
        ]);
    }

    protected function send(int $orderId, ?string $uuid = null): TestResponse
    {
        return $this->postJson("/api/orders/{$orderId}/send", ['client_uuid' => $uuid ?? (string) Str::uuid()]);
    }
}
