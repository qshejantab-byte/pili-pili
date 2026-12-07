<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Front office / back office: who may switch to the back office is the "backoffice.access" permission. */
class BackOfficeAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_venue_gives_back_office_to_the_owner_and_the_manager_role_only(): void
    {
        $this->assertTrue(PermissionCatalog::exists('backoffice.access'));
        $this->postJson('/api/setup', ['venue_name' => 'Pili Pili', 'owner_name' => 'Owner', 'username' => 'owner', 'pin' => '4826', 'pin_confirmation' => '4826', 'locale' => 'en'])->assertSuccessful();

        $this->assertContains('backoffice.access', $this->getJson('/api/auth/me')->assertOk()->json('permissions'), 'the Owner has every permission');
        $roles = Role::with('permissions')->get()->mapWithKeys(fn (Role $r) => [$r->name => $r->permissions->pluck('key')->contains('backoffice.access')]);
        $this->assertSame(['Bartender' => false, 'Cashier' => false, 'Manager' => true, 'Waiter' => false], $roles->sortKeys()->all());
    }

    public function test_the_owner_can_give_or_take_back_office_access_on_any_role(): void
    {
        $this->seedVenue();
        $this->actingAs($this->owner());
        $role = $this->postJson('/api/roles', ['name' => 'Supervisor', 'permissions' => ['tables.view_all', 'backoffice.access']])->assertCreated()->json();
        $this->assertContains('backoffice.access', Role::find($role['id'])->permissions->pluck('key')->all());
        $this->patchJson("/api/roles/{$role['id']}", ['permissions' => ['tables.view_all']])->assertOk();
        $this->assertNotContains('backoffice.access', Role::find($role['id'])->permissions->pluck('key')->all());
    }
}
