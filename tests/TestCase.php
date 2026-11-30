<?php

namespace Tests;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Safety net: tests wipe the database, so never run them against a non-test database.
        $database = DB::connection()->getDatabaseName();
        if (! str_ends_with((string) $database, '_test')) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]. Use a *_test database.");
        }

        // Stateful SPA requests: Sanctum treats requests from this origin as first-party.
        $this->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);
    }

    protected function seedVenue(): Setting
    {
        Permission::syncCatalog();

        return Setting::create(['venue_name' => 'Test Venue', 'idle_timeout_minutes' => 15]);
    }

    protected function owner(): User
    {
        return User::factory()->owner()->create();
    }

    /** @param list<string> $permissions */
    protected function userWith(array $permissions, string $roleName = 'Custom'): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);
        $role->permissions()->sync(Permission::idsFor($permissions));

        return User::factory()->create(['role_id' => $role->id]);
    }
}
