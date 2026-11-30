<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SetupTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'venue_name' => 'Pili Pili',
            'owner_name' => 'Owner Person',
            'username' => 'Owner',
            'pin' => '2580',
            'pin_confirmation' => '2580',
            'locale' => 'fr',
        ], $overrides);
    }

    public function test_reports_setup_needed_on_a_fresh_install(): void
    {
        $this->getJson('/api/setup/status')->assertOk()->assertExactJson(['needs_setup' => true]);
    }

    public function test_first_setup_creates_owner_roles_and_logs_in(): void
    {
        $this->postJson('/api/setup', $this->payload())
            ->assertCreated()
            ->assertJsonPath('user.is_owner', true)
            ->assertJsonPath('user.username', 'owner')
            ->assertJsonPath('settings.venue_name', 'Pili Pili');

        $owner = User::sole();
        $this->assertTrue($owner->is_owner);
        $this->assertNotSame('2580', $owner->pin_hash);
        $this->assertSame(['Bartender', 'Cashier', 'Manager', 'Waiter'], Role::orderBy('name')->pluck('name')->all());
        $this->assertAuthenticatedAs($owner);
        $this->assertDatabaseHas('audit_log', ['action' => 'setup.completed', 'user_id' => $owner->id]);
        $this->getJson('/api/setup/status')->assertExactJson(['needs_setup' => false]);
    }

    public function test_setup_cannot_run_twice(): void
    {
        $this->postJson('/api/setup', $this->payload())->assertCreated();
        $this->postJson('/api/auth/logout');

        $this->postJson('/api/setup', $this->payload(['username' => 'intruder']))->assertStatus(409);
        $this->assertSame(1, User::count());
    }

    public function test_database_refuses_a_second_owner(): void
    {
        User::factory()->owner()->create();

        $this->expectException(UniqueConstraintViolationException::class);
        User::factory()->owner()->create();
    }

    #[DataProvider('weakPins')]
    public function test_weak_or_malformed_pins_are_rejected(string $pin): void
    {
        $this->postJson('/api/setup', $this->payload(['pin' => $pin, 'pin_confirmation' => $pin]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pin');

        $this->assertSame(0, AuditLog::count());
    }

    public static function weakPins(): array
    {
        return [['123'], ['1234567'], ['12a4'], ['1111'], ['1234'], ['654321'], ['000000']];
    }
}
