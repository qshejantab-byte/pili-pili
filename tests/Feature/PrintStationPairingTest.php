<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The installer trades a short pairing code for the print station's key: no key or file is copied by hand. */
class PrintStationPairingTest extends TestCase
{
    use RefreshDatabase;

    private User $ownerUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedVenue();
        $this->ownerUser = $this->owner();
    }

    /** As the installer: no session, no Referer (not a first-party browser request). */
    private function pair(string $code): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $res = $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->postJson('/api/pair', ['code' => $code, 'hostname' => 'BAR-PC']);
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $res;
    }

    private function heartbeat(string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $res = $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->withToken($token)->postJson('/api/agent/heartbeat', ['version' => '1.8.0']);
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $res;
    }

    public function test_a_new_station_gets_a_pairing_code_that_the_installer_trades_once_for_its_key(): void
    {
        $created = $this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => 'Bar PC'])->assertCreated();
        $code = $created->json('pairing_code');
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/', $code);
        $this->assertNotNull($created->json('pairing_expires_at'));
        $manualToken = $created->json('token');

        // Typed in lower case without the dash: still accepted.
        $paired = $this->pair(strtolower(str_replace('-', '', $code)))->assertOk()->assertJsonPath('name', 'Bar PC');
        $this->heartbeat($paired->json('token'))->assertOk();
        $this->heartbeat($manualToken)->assertUnauthorized(); // pairing replaces the earlier key

        $agent = Agent::where('name', 'Bar PC')->sole();
        $this->assertNotNull($agent->paired_at);
        $this->assertNull($agent->pairing_code_hash);
        $this->assertSame('BAR-PC', AuditLog::where('action', 'agent.paired')->sole()->after['hostname']);

        $this->pair($code)->assertUnprocessable()->assertJsonValidationErrors('code'); // works once
    }

    public function test_wrong_expired_and_removed_codes_are_refused(): void
    {
        $this->pair('ABCD-EFGH')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->pair('short')->assertUnprocessable();

        $agentId = $this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => 'Kitchen PC'])->assertCreated()->json('agent.id');
        $code = $this->postJson("/api/agents/{$agentId}/pairing-code")->assertOk()->json('pairing_code');
        Agent::whereKey($agentId)->update(['pairing_expires_at' => now()->subMinute()]); // older than Agent::PAIRING_MINUTES
        $this->pair($code)->assertUnprocessable();

        $code = $this->actingAs($this->ownerUser)->postJson("/api/agents/{$agentId}/pairing-code")->assertOk()->json('pairing_code');
        $this->postJson("/api/agents/{$agentId}/revoke")->assertOk();
        $this->pair($code)->assertUnprocessable();
        $this->actingAs($this->ownerUser)->postJson("/api/agents/{$agentId}/pairing-code")->assertUnprocessable();
    }

    public function test_a_new_code_moves_the_station_to_another_pc_and_only_printer_managers_get_codes(): void
    {
        $agentId = $this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => 'Bar PC'])->assertCreated()->json('agent.id');
        $first = $this->postJson("/api/agents/{$agentId}/pairing-code")->json('pairing_code');
        $second = $this->postJson("/api/agents/{$agentId}/pairing-code")->json('pairing_code');
        $this->pair($first)->assertUnprocessable(); // the newer code replaced it

        $oldPc = $this->pair($second)->assertOk()->json('token');
        $third = $this->actingAs($this->ownerUser)->postJson("/api/agents/{$agentId}/pairing-code")->json('pairing_code');
        $newPc = $this->pair($third)->assertOk()->json('token');
        $this->heartbeat($newPc)->assertOk();
        $this->heartbeat($oldPc)->assertUnauthorized(); // one station, one PC

        $waiter = $this->userWith(['orders.create']);
        $this->actingAs($waiter)->postJson("/api/agents/{$agentId}/pairing-code")->assertForbidden();
    }
}
