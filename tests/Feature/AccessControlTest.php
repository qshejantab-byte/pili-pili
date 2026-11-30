<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedVenue();
    }

    private function newUserPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Waiter',
            'username' => 'waiter1',
            'pin' => '4826',
            'pin_confirmation' => '4826',
            'locale' => 'en',
        ], $overrides);
    }

    // ── Done-when (plan §8 Phase 0): the Owner creates users and roles ──

    public function test_owner_creates_a_role_and_a_user_in_it(): void
    {
        $owner = $this->owner();

        $roleId = $this->actingAs($owner)
            ->postJson('/api/roles', ['name' => 'Runner', 'permissions' => ['orders.create', 'orders.send']])
            ->assertCreated()
            ->json('id');

        $this->postJson('/api/users', $this->newUserPayload(['role_id' => $roleId]))
            ->assertCreated()
            ->assertJsonPath('permissions', ['orders.create', 'orders.send']);

        $this->assertDatabaseHas('audit_log', ['action' => 'role.created', 'user_id' => $owner->id]);
        $this->assertDatabaseHas('audit_log', ['action' => 'user.created', 'user_id' => $owner->id]);
    }

    public function test_owner_has_every_permission(): void
    {
        $this->assertSame(PermissionCatalog::all(), $this->owner()->effectivePermissions());
    }

    // ── Done-when: a blocked action is refused by the server ──

    public function test_blocked_action_is_refused_and_audited(): void
    {
        $waiter = $this->userWith(['orders.create']);

        $this->actingAs($waiter)->getJson('/api/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
        $this->postJson('/api/roles', ['name' => 'X', 'permissions' => []])->assertForbidden();
        $this->getJson('/api/audit')->assertForbidden();
        $this->patchJson('/api/settings', ['idle_timeout_minutes' => 480])->assertForbidden();

        $this->assertSame(4, AuditLog::where('action', 'access.denied')->where('user_id', $waiter->id)->count());
    }

    public function test_guests_are_refused(): void
    {
        $this->getJson('/api/users')->assertUnauthorized();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_per_user_deny_beats_role_and_grant_adds(): void
    {
        $user = $this->userWith(['users.manage', 'audit.view']);
        $owner = $this->owner();

        $this->actingAs($owner)->putJson("/api/users/{$user->id}/permissions", ['overrides' => [
            ['key' => 'audit.view', 'effect' => 'deny'],
            ['key' => 'reports.sales', 'effect' => 'grant'],
        ]])->assertOk()->assertJsonPath('permissions', ['reports.sales', 'users.manage']);

        $this->actingAs($user->fresh())->getJson('/api/audit')->assertForbidden();
        $this->assertDatabaseHas('audit_log', ['action' => 'user.permissions_changed', 'entity_id' => $user->id]);
    }

    // ── Privilege escalation ──

    public function test_manager_cannot_assign_a_role_with_permissions_they_lack(): void
    {
        $manager = $this->userWith(['users.manage'], 'Manager');
        $admin = Role::create(['name' => 'Admin']);
        $admin->permissions()->sync(Permission::idsFor(['settings.manage']));

        $this->actingAs($manager)
            ->postJson('/api/users', $this->newUserPayload(['role_id' => $admin->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('role_id');
    }

    public function test_manager_cannot_grant_overrides_they_lack(): void
    {
        $manager = $this->userWith(['users.manage'], 'Manager');
        $waiter = User::factory()->create();

        $this->actingAs($manager)->putJson("/api/users/{$waiter->id}/permissions", ['overrides' => [
            ['key' => 'settings.manage', 'effect' => 'grant'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('overrides');
    }

    public function test_nobody_changes_their_own_access(): void
    {
        $manager = $this->userWith(['users.manage', 'roles.manage'], 'Manager');
        $other = Role::create(['name' => 'Other']);

        $this->actingAs($manager);
        $this->patchJson("/api/users/{$manager->id}", ['role_id' => $other->id])->assertForbidden();
        $this->putJson("/api/users/{$manager->id}/permissions", ['overrides' => []])->assertForbidden();
        $this->patchJson("/api/roles/{$manager->role_id}", ['permissions' => ['users.manage']])->assertForbidden();
    }

    public function test_role_edits_are_limited_to_held_permissions(): void
    {
        $manager = $this->userWith(['roles.manage', 'orders.create'], 'Manager');
        $waiter = Role::create(['name' => 'Waiter']);

        $this->actingAs($manager);
        $this->patchJson("/api/roles/{$waiter->id}", ['permissions' => ['orders.create']])->assertOk();
        $this->patchJson("/api/roles/{$waiter->id}", ['permissions' => ['orders.create', 'payments.reverse']])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $this->postJson('/api/roles', ['name' => 'Boss', 'permissions' => ['settings.manage']])->assertUnprocessable();
    }

    // ── Owner protection ──

    public function test_owner_cannot_be_changed_by_anyone_else(): void
    {
        $owner = $this->owner();
        $manager = $this->userWith(['users.manage'], 'Manager');

        $this->actingAs($manager);
        $this->patchJson("/api/users/{$owner->id}", ['active' => false])->assertForbidden();
        $this->patchJson("/api/users/{$owner->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->putJson("/api/users/{$owner->id}/pin", ['pin' => '4826', 'pin_confirmation' => '4826'])->assertForbidden();
        $this->putJson("/api/users/{$owner->id}/permissions", ['overrides' => []])->assertForbidden();

        $this->assertTrue($owner->fresh()->active);
        $this->assertNotSame('Hacked', $owner->fresh()->name);
    }

    public function test_owner_cannot_deactivate_or_demote_themselves(): void
    {
        $owner = $this->owner();
        $role = Role::create(['name' => 'Waiter']);

        $this->actingAs($owner);
        $this->patchJson("/api/users/{$owner->id}", ['active' => false])->assertForbidden();
        $this->patchJson("/api/users/{$owner->id}", ['role_id' => $role->id])->assertForbidden();
        $this->patchJson("/api/users/{$owner->id}", ['name' => 'Renamed'])->assertOk();
    }

    public function test_role_in_use_cannot_be_deleted(): void
    {
        $user = $this->userWith(['orders.create'], 'Waiter');

        $this->actingAs($this->owner())->deleteJson("/api/roles/{$user->role_id}")->assertUnprocessable();
        $this->assertDatabaseHas('roles', ['id' => $user->role_id]);
    }

    public function test_manager_unlocks_a_locked_user(): void
    {
        $manager = $this->userWith(['users.manage'], 'Manager');
        $locked = User::factory()->create(['locked_until' => now()->addMinutes(10)]);

        $this->actingAs($manager)->postJson("/api/users/{$locked->id}/unlock")
            ->assertOk()->assertJsonPath('locked_until', null);
        $this->assertDatabaseHas('audit_log', ['action' => 'user.unlocked', 'entity_id' => $locked->id]);
    }

    // ── Audit log ──

    public function test_audit_log_is_append_only(): void
    {
        $entry = AuditLog::create(['action' => 'test.entry']);

        try {
            $entry->update(['action' => 'changed']);
            $this->fail('Audit row was updated.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $entry->delete();
    }

    public function test_audit_viewer_sees_paginated_entries(): void
    {
        $auditor = $this->userWith(['audit.view']);
        AuditLog::create(['action' => 'auth.login', 'user_id' => $auditor->id]);

        $this->actingAs($auditor)->getJson('/api/audit?action=auth.')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'auth.login')
            ->assertJsonPath('data.0.user.id', $auditor->id);
    }

    public function test_settings_update_is_validated_and_audited(): void
    {
        $this->actingAs($this->owner());

        $this->patchJson('/api/settings', ['idle_timeout_minutes' => 0])->assertUnprocessable();
        $this->patchJson('/api/settings', ['idle_timeout_minutes' => 30])->assertOk()->assertJsonPath('idle_timeout_minutes', 30);
        $this->assertDatabaseHas('audit_log', ['action' => 'settings.updated']);
    }
}
