<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\DiningTable;
use App\Models\Printer;
use App\Models\Setting;
use App\Models\VoidReason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Phase 1: settings, printers, departments, floor plan, void reasons. */
class VenueSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedVenue();
    }

    /** @return array<string, array{string, string}> */
    public static function protectedRoutes(): array
    {
        return [
            'settings show' => ['GET', '/api/settings'],
            'settings update' => ['PATCH', '/api/settings'],
            'logo upload' => ['POST', '/api/settings/logo'],
            'logo delete' => ['DELETE', '/api/settings/logo'],
            'void reasons list' => ['GET', '/api/void-reasons'],
            'void reasons create' => ['POST', '/api/void-reasons'],
            'void reasons order' => ['PUT', '/api/void-reasons/order'],
            'tables list' => ['GET', '/api/tables'],
            'tables create' => ['POST', '/api/tables'],
            'tables bulk' => ['POST', '/api/tables/bulk'],
            'printers list' => ['GET', '/api/printers'],
            'printers create' => ['POST', '/api/printers'],
            'departments list' => ['GET', '/api/departments'],
            'departments create' => ['POST', '/api/departments'],
            'departments order' => ['PUT', '/api/departments/order'],
            'menu tree' => ['GET', '/api/menu'],
            'menus create' => ['POST', '/api/menus'],
            'menus order' => ['PUT', '/api/menus/order'],
            'categories create' => ['POST', '/api/categories'],
            'items create' => ['POST', '/api/items'],
        ];
    }

    #[DataProvider('protectedRoutes')]
    public function test_every_phase1_route_refuses_users_without_permission(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertUnauthorized();

        $waiter = $this->userWith(['orders.create', 'orders.send']);
        $this->actingAs($waiter)->json($method, $uri)->assertForbidden();
        $this->assertDatabaseHas('audit_log', ['action' => 'access.denied', 'user_id' => $waiter->id]);
    }

    public function test_record_routes_with_ids_refuse_users_without_permission(): void
    {
        $printer = Printer::create(['name' => 'Kitchen', 'ip' => '192.168.1.50', 'paper_mm' => 80]);
        $department = Department::create(['name' => 'Kitchen']);
        $table = DiningTable::create(['name' => 'T1']);
        $reason = VoidReason::create(['name' => 'Wrong order']);

        $this->actingAs($this->userWith(['orders.create']));
        foreach ([
            ['PATCH', "/api/printers/{$printer->id}"], ['DELETE', "/api/printers/{$printer->id}"],
            ['PATCH', "/api/departments/{$department->id}"], ['DELETE', "/api/departments/{$department->id}"],
            ['PATCH', "/api/tables/{$table->id}"], ['DELETE', "/api/tables/{$table->id}"],
            ['PATCH', "/api/void-reasons/{$reason->id}"], ['DELETE', "/api/void-reasons/{$reason->id}"],
        ] as [$method, $uri]) {
            $this->json($method, $uri, ['name' => 'X'])->assertForbidden();
        }
        $this->assertDatabaseHas('printers', ['name' => 'Kitchen']);
        $this->assertDatabaseHas('dining_tables', ['name' => 'T1']);
    }

    // ── Settings ──

    public function test_owner_updates_bill_settings_and_changes_are_audited(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->patchJson('/api/settings', [
            'phone' => '+250 788 123 456',
            'receipt_footer' => 'Thank you! Murakoze!',
            'service_charge_enabled' => true,
            'service_charge_percent' => 10,
            'service_charge_optional' => true,
            'tips_enabled' => false,
            'ticket_locale' => 'fr',
        ])->assertOk()
            ->assertJsonPath('service_charge_percent', 10)
            ->assertJsonPath('tips_enabled', false)
            ->assertJsonPath('currency', 'RWF')
            ->assertJsonPath('ticket_locale', 'fr');

        $log = $this->latestAudit('settings.updated');
        $this->assertSame($owner->id, $log->user_id);
        $this->assertFalse($log->before['service_charge_enabled']);
        $this->assertTrue($log->after['service_charge_enabled']);
    }

    public function test_settings_are_validated(): void
    {
        $this->actingAs($this->owner())->patchJson('/api/settings', [
            'venue_name' => '',
            'phone' => 'call me',
            'service_charge_percent' => 45,
            'ticket_locale' => 'de',
        ])->assertUnprocessable()->assertJsonValidationErrors(['venue_name', 'phone', 'service_charge_percent', 'ticket_locale']);

        $this->patchJson('/api/settings', ['service_charge_percent' => 12.345])->assertJsonValidationErrors('service_charge_percent');
        $this->patchJson('/api/settings', ['currency' => 'USD'])->assertOk()->assertJsonPath('currency', 'RWF');
    }

    public function test_logo_is_re_encoded_served_publicly_and_replaced(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner());

        $url = $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->image('logo.jpg', 1200, 600)])
            ->assertOk()->json('logo_url');
        $this->assertNotNull($url);

        $path = Setting::current()->logo_path;
        Storage::disk('local')->assertExists($path);
        [$width, $height, $type] = getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertSame([512, 256, IMAGETYPE_PNG], [$width, $height, $type]);

        // Replacing deletes the old file.
        $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->image('new.png', 100, 100)])->assertOk();
        Storage::disk('local')->assertMissing($path);

        // Public, so the login screen and printed bills can use it.
        $this->app['auth']->forgetGuards();
        $this->get('/api/venue/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_non_images_and_svg_are_refused_as_logo(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner());

        $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->create('logo.svg', 5, 'image/svg+xml')])
            ->assertUnprocessable()->assertJsonValidationErrors('logo');
        $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.png', 'not an image')])
            ->assertUnprocessable();
        $this->assertNull(Setting::current()->logo_path);
        $this->get('/api/venue/logo')->assertNotFound();
    }

    public function test_logo_can_be_removed(): void
    {
        Storage::fake('local');
        $this->actingAs($this->owner());
        $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->image('logo.png', 50, 50)])->assertOk();
        $path = Setting::current()->logo_path;

        $this->deleteJson('/api/settings/logo')->assertOk()->assertJsonPath('logo_url', null);
        Storage::disk('local')->assertMissing($path);
        $this->assertNotNull($this->latestAudit('settings.logo_removed'));
    }

    // ── Printers and departments ──

    public function test_owner_sets_up_printers_with_paper_size_and_fallback(): void
    {
        $this->actingAs($this->owner());

        $bar = $this->postJson('/api/printers', ['name' => 'Bar', 'ip' => '192.168.1.51', 'paper_mm' => 58])
            ->assertCreated()->assertJsonPath('port', 9100)->assertJsonPath('active', true)->json('id');
        $this->postJson('/api/printers', [
            'name' => 'Kitchen', 'ip' => '192.168.1.50', 'port' => 9100, 'paper_mm' => 80, 'fallback_printer_id' => $bar,
        ])->assertCreated()->assertJsonPath('fallback.name', 'Bar');

        $this->postJson('/api/printers', ['name' => 'Cash', 'ip' => '192.168.1.52', 'paper_mm' => 75])
            ->assertJsonValidationErrors('paper_mm');
        $this->postJson('/api/printers', ['name' => 'Bad', 'ip' => '999.1.1.1', 'paper_mm' => 80])
            ->assertJsonValidationErrors('ip');
        $this->postJson('/api/printers', ['name' => 'Same address', 'ip' => '192.168.1.51', 'paper_mm' => 80])
            ->assertJsonValidationErrors('ip');
        $this->postJson('/api/printers', ['name' => 'Other port', 'ip' => '192.168.1.51', 'port' => 9101, 'paper_mm' => 112])
            ->assertCreated();
        $this->patchJson("/api/printers/{$bar}", ['fallback_printer_id' => $bar])
            ->assertJsonValidationErrors('fallback_printer_id');

        $this->assertDatabaseCount('printers', 3);
        $this->assertNotNull($this->latestAudit('printer.created'));
    }

    public function test_printer_in_use_cannot_be_deleted_but_can_be_turned_off(): void
    {
        $owner = $this->owner();
        $backup = Printer::create(['name' => 'Backup', 'ip' => '10.0.0.2', 'paper_mm' => 80]);
        $main = Printer::create(['name' => 'Main', 'ip' => '10.0.0.1', 'paper_mm' => 80, 'fallback_printer_id' => $backup->id]);
        Department::create(['name' => 'Kitchen', 'printer_id' => $main->id]);

        $this->actingAs($owner)->deleteJson("/api/printers/{$main->id}")->assertStatus(409)->assertJsonPath('code', 'in_use');
        $this->deleteJson("/api/printers/{$backup->id}")->assertStatus(409);
        $this->patchJson("/api/printers/{$main->id}", ['active' => false])->assertOk()->assertJsonPath('active', false);

        $unused = Printer::create(['name' => 'Spare', 'ip' => '10.0.0.3', 'paper_mm' => 58]);
        $this->deleteJson("/api/printers/{$unused->id}")->assertNoContent();
        $this->assertNotNull($this->latestAudit('printer.deleted'));
    }

    public function test_department_printer_routing_needs_printers_manage(): void
    {
        $printer = Printer::create(['name' => 'Kitchen', 'ip' => '10.0.0.1', 'paper_mm' => 80]);

        $menuEditor = $this->userWith(['menu.manage'], 'Menu editor');
        $id = $this->actingAs($menuEditor)->postJson('/api/departments', ['name' => 'Kitchen'])->assertCreated()->json('id');
        $this->postJson('/api/departments', ['name' => 'Bar', 'printer_id' => $printer->id])->assertForbidden();
        $this->patchJson("/api/departments/{$id}", ['printer_id' => $printer->id])->assertForbidden();
        $this->patchJson("/api/departments/{$id}", ['name' => 'Hot kitchen'])->assertOk();

        $printerTech = $this->userWith(['printers.manage'], 'Printer tech');
        $this->actingAs($printerTech)->patchJson("/api/departments/{$id}", ['printer_id' => $printer->id])
            ->assertOk()->assertJsonPath('printer.name', 'Kitchen');
        $this->patchJson("/api/departments/{$id}", ['name' => 'Renamed'])->assertForbidden();
        $this->getJson('/api/departments')->assertOk()->assertJsonCount(1, 'data');

        $this->assertDatabaseHas('departments', ['id' => $id, 'name' => 'Hot kitchen', 'printer_id' => $printer->id]);
    }

    public function test_departments_are_reordered_only_with_the_full_list(): void
    {
        $this->actingAs($this->owner());
        $a = $this->postJson('/api/departments', ['name' => 'Kitchen'])->json('id');
        $b = $this->postJson('/api/departments', ['name' => 'Bar'])->json('id');
        $c = $this->postJson('/api/departments', ['name' => 'Pastry'])->json('id');

        $this->putJson('/api/departments/order', ['ids' => [$c, $a, $b]])->assertOk();
        $this->assertSame([$c, $a, $b], $this->getJson('/api/departments')->json('data.*.id'));

        $this->putJson('/api/departments/order', ['ids' => [$a, $b]])->assertUnprocessable();
        $this->putJson('/api/departments/order', ['ids' => [$a, $b, 99999]])->assertUnprocessable();
    }

    // ── Floor plan ──

    public function test_owner_builds_the_floor_plan_including_a_numbered_range(): void
    {
        $this->actingAs($this->owner());

        $this->postJson('/api/tables', ['name' => 'Bar 1', 'area' => 'Bar', 'seats' => 2])->assertCreated()->assertJsonPath('status', 'free');
        $this->postJson('/api/tables/bulk', ['prefix' => 'T', 'from' => 1, 'to' => 12, 'area' => 'Terrace', 'seats' => 4])
            ->assertCreated()->assertJsonPath('created', 12);

        $this->assertDatabaseCount('dining_tables', 13);
        $this->assertDatabaseHas('dining_tables', ['name' => 'T12', 'area' => 'Terrace', 'seats' => 4]);
        $this->assertNotNull($this->latestAudit('dining_table.bulk_created'));

        $this->postJson('/api/tables/bulk', ['prefix' => 'T', 'from' => 10, 'to' => 14])
            ->assertJsonValidationErrors('from');
        $this->postJson('/api/tables/bulk', ['prefix' => 'X', 'from' => 1, 'to' => 101])
            ->assertJsonValidationErrors('to');
        $this->postJson('/api/tables', ['name' => 'T1'])->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('dining_tables', 13);
    }

    public function test_table_status_cannot_be_edited_by_hand(): void
    {
        $table = DiningTable::create(['name' => 'T1']);

        $this->actingAs($this->owner())->patchJson("/api/tables/{$table->id}", ['status' => 'billed', 'seats' => 6])
            ->assertOk()->assertJsonPath('status', 'free')->assertJsonPath('seats', 6);
    }

    // ── Void reasons ──

    public function test_void_reasons_are_managed_with_settings_permission(): void
    {
        $manager = $this->userWith(['settings.manage'], 'Manager');

        $id = $this->actingAs($manager)->postJson('/api/void-reasons', ['name' => 'Customer changed mind'])->assertCreated()->json('id');
        $this->postJson('/api/void-reasons', ['name' => 'Spilled'])->assertCreated();
        $this->postJson('/api/void-reasons', ['name' => 'Spilled'])->assertJsonValidationErrors('name');
        $this->patchJson("/api/void-reasons/{$id}", ['active' => false])->assertOk()->assertJsonPath('active', false);

        $this->assertSame(['Customer changed mind', 'Spilled'], $this->getJson('/api/void-reasons')->json('data.*.name'));
        $this->deleteJson("/api/void-reasons/{$id}")->assertNoContent();
    }

    private function latestAudit(string $action): ?AuditLog
    {
        return AuditLog::where('action', $action)->latest('id')->first();
    }
}
