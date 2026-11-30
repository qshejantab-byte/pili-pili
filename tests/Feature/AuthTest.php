<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceSessionPolicy;
use App\Models\Setting;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedVenue();
    }

    private function login(string $username, string $pin = UserFactory::PIN)
    {
        return $this->postJson('/api/auth/login', ['username' => $username, 'pin' => $pin]);
    }

    public function test_user_logs_in_with_username_and_pin(): void
    {
        $user = $this->userWith(['orders.create']);

        $this->login(strtoupper($user->username))
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('permissions', ['orders.create']);

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_log', ['action' => 'auth.login', 'user_id' => $user->id]);
    }

    public function test_wrong_pin_unknown_user_and_inactive_user_get_the_same_answer(): void
    {
        $user = User::factory()->create();
        $inactive = User::factory()->inactive()->create();

        $messages = [
            $this->login($user->username, '9137')->assertUnprocessable()->json('errors.pin'),
            $this->login('nobody-here')->assertUnprocessable()->json('errors.pin'),
            $this->login($inactive->username)->assertUnprocessable()->json('errors.pin'),
        ];

        $this->assertCount(1, array_unique(array_map('json_encode', $messages)));
        $this->assertGuest();
        $this->assertDatabaseCount('audit_log', 3);
    }

    public function test_five_wrong_pins_lock_the_account_for_fifteen_minutes(): void
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 4; $i++) {
            $this->login($user->username, '9137')->assertUnprocessable();
        }
        $this->login($user->username, '9137')->assertStatus(423)->assertJsonPath('code', 'locked');

        // Even the right PIN is refused while locked.
        $this->login($user->username)->assertStatus(423);
        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', ['action' => 'auth.locked', 'user_id' => $user->id]);

        $this->travel(User::LOCKOUT_MINUTES + 1)->minutes();
        $this->login($user->username)->assertOk();
    }

    public function test_session_ends_after_the_idle_timeout(): void
    {
        Setting::query()->update(['idle_timeout_minutes' => 5]);
        $user = User::factory()->create();
        $key = EnforceSessionPolicy::SESSION_KEY;

        $this->actingAs($user)->withSession([$key => now()->subMinutes(4)->getTimestamp()])
            ->getJson('/api/auth/me')->assertOk();

        $this->actingAs($user)->withSession([$key => now()->subMinutes(6)->getTimestamp()])
            ->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('reason', 'idle');
        $this->assertDatabaseHas('audit_log', ['action' => 'auth.session_ended', 'user_id' => $user->id]);
    }

    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        $user = User::factory()->create();
        $this->login($user->username)->assertOk();

        $user->update(['active' => false]);
        $this->app['auth']->forgetGuards(); // a real next request reloads the user from the database

        $this->getJson('/api/auth/me')->assertUnauthorized()->assertJsonPath('reason', 'inactive');
    }

    public function test_user_changes_own_pin_with_current_pin(): void
    {
        $user = User::factory()->create();
        $this->login($user->username)->assertOk();

        $this->putJson('/api/auth/pin', ['current_pin' => '0000', 'pin' => '4826', 'pin_confirmation' => '4826'])
            ->assertJsonValidationErrors('current_pin');
        $this->putJson('/api/auth/pin', ['current_pin' => UserFactory::PIN, 'pin' => '4826', 'pin_confirmation' => '4826'])
            ->assertNoContent();

        $this->postJson('/api/auth/logout')->assertNoContent();
        $this->login($user->username, '4826')->assertOk();
    }

    public function test_messages_follow_the_user_language(): void
    {
        $this->withHeaders(['Accept-Language' => 'fr'])
            ->postJson('/api/auth/login', ['username' => 'nobody', 'pin' => '9137'])
            ->assertJsonPath('errors.pin.0', "Nom d'utilisateur ou code PIN incorrect.");
    }
}
