<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\DiningTable;
use App\Models\Order;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\TableAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/** Phase 3, cloud side: agent authentication, leasing, results, retries, dead jobs and health. */
class PrintQueueTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    private string $token;

    private Agent $agent;

    private User $ownerUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
        $this->ownerUser = $this->owner();
        $created = $this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => 'Bar PC'])->assertCreated();
        $this->token = $created->json('token');
        $this->agent = Agent::findOrFail($created->json('agent.id'));
    }

    /** Calls an agent endpoint as the print service (no staff session). */
    private function asAgent(string $uri, array $body = [], ?string $token = null): TestResponse
    {
        // Exactly like the real agent: a bearer token, no browser Referer, so no session is involved.
        $this->app['auth']->forgetGuards();
        $response = $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])
            ->withToken($token ?? $this->token)->postJson("/api/agent{$uri}", $body);
        // Each production request starts clean; in a test, clear what the token request left behind.
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $response;
    }

    /** Sends an order with one Kitchen item and one Bar item (2 jobs). Returns the jobs by printer name. */
    private function sendOrder(): array
    {
        $waiter = $this->waiter(['orders.reprint'], $this->t1);
        $orderId = $this->openOrder($waiter, $this->t1);
        $this->addLine($orderId, $this->brochette);
        $this->addLine($orderId, $this->primus);
        $this->send($orderId)->assertCreated();

        return PrintJob::with('printer')->get()->keyBy(fn ($j) => $j->printer->name)->all();
    }

    private function ack(PrintJob $job, string $result, array $extra = []): TestResponse
    {
        return $this->asAgent("/jobs/{$job->id}/ack", ['lease_token' => $job->fresh()->lease_token, 'result' => $result, ...$extra]);
    }

    // ── Authentication and isolation ──

    public function test_agent_routes_need_a_print_service_token_and_staff_routes_refuse_it(): void
    {
        // A logged-in staff member cannot act as a print service.
        $this->actingAs($this->ownerUser)->postJson('/api/agent/jobs/lease')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->postJson('/api/agent/jobs/lease')->assertUnauthorized();
        $this->asAgent('/jobs/lease', token: 'not-a-token')->assertUnauthorized();

        // The agent token opens nothing on the staff side.
        foreach (['/api/auth/me', '/api/users'] as $staffRoute) {
            $this->app['auth']->forgetGuards();
            $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->withToken($this->token)
                ->getJson($staffRoute)->assertUnauthorized();
        }

        $this->asAgent('/jobs/lease')->assertOk();
    }

    public function test_a_revoked_print_service_is_locked_out(): void
    {
        $this->actingAs($this->ownerUser)->postJson("/api/agents/{$this->agent->id}/revoke")->assertOk()->assertJsonPath('revoked', true);
        $this->asAgent('/jobs/lease')->assertUnauthorized();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertNotNull(AuditLog::where('action', 'agent.revoked')->first());
    }

    public function test_the_token_is_shown_once_and_only_its_hash_is_stored(): void
    {
        [$id, $plain] = explode('|', $this->token, 2);
        $this->assertSame(hash('sha256', $plain), \DB::table('personal_access_tokens')->where('id', $id)->value('token'));

        $list = $this->actingAs($this->ownerUser)->getJson('/api/agents')->assertOk();
        $this->assertStringNotContainsString($plain, $list->getContent());
    }

    public function test_managing_print_services_needs_the_printer_permission(): void
    {
        $this->actingAs($this->userWith(['printers.view_health'], 'Viewer'));
        $this->getJson('/api/agents')->assertForbidden();
        $this->postJson('/api/agents', ['name' => 'X'])->assertForbidden();
        $this->postJson("/api/agents/{$this->agent->id}/revoke")->assertForbidden();
        $this->postJson("/api/printers/{$this->kitchenPrinter->id}/test-print")->assertForbidden();
        $this->getJson('/api/printers/health')->assertOk();
        $this->getJson('/api/alerts')->assertOk();
    }

    // ── Heartbeat ──

    public function test_heartbeat_records_the_agent_and_printer_health(): void
    {
        $this->asAgent('/heartbeat', [
            'version' => '1.0.0', 'hostname' => 'BAR-PC', 'outbox_pending' => 2,
            'printers' => [
                ['printer_id' => $this->kitchenPrinter->id, 'state' => 'online', 'latency_ms' => 4],
                ['printer_id' => $this->barPrinter->id, 'state' => 'paper_out', 'detail' => 'paper end'],
                ['printer_id' => 999999, 'state' => 'online'],
            ],
        ])->assertOk()->assertJsonCount(3, 'printers')->assertJsonPath('poll_seconds', 1.5);

        $agent = $this->agent->fresh();
        $this->assertTrue($agent->isOnline());
        $this->assertSame('BAR-PC', $agent->hostname);
        $this->assertSame(2, $agent->outbox_pending);
        $this->assertSame('paper_out', PrinterStatus::find($this->barPrinter->id)->state);
        $this->assertNull(PrinterStatus::find(999999));

        $this->asAgent('/heartbeat', ['printers' => [['printer_id' => $this->barPrinter->id, 'state' => 'online']]]);
        $this->assertSame(1, AuditLog::where('action', 'printer.state_changed')->count());
    }

    // ── Leasing ──

    public function test_each_printer_is_its_own_queue_with_one_job_in_flight(): void
    {
        $jobs = $this->sendOrder();
        $second = $this->sendSecondKitchenTicket();

        $leased = $this->asAgent('/jobs/lease')->assertOk()->json('jobs');
        $this->assertEqualsCanonicalizing([$jobs['Kitchen printer']->id, $jobs['Bar printer']->id], array_column($leased, 'id'));
        $kitchen = collect($leased)->firstWhere('printer_id', $this->kitchenPrinter->id);
        $this->assertSame(1, $kitchen['attempt']);
        $this->assertSame('Kitchen', $kitchen['payload']['sections'][0]['department']);
        $this->assertSame('10.0.0.1', $kitchen['printer']['ip']);

        // While the kitchen ticket is out, the next kitchen ticket waits (tickets print in order).
        $this->assertSame([], $this->asAgent('/jobs/lease')->json('jobs'));

        $this->ack($jobs['Kitchen printer'], 'printed')->assertOk()->assertJsonPath('status', 'printed');
        $this->assertSame([$second->id], array_column($this->asAgent('/jobs/lease')->json('jobs'), 'id'));
    }

    public function test_a_broken_printer_does_not_hold_up_another_printer(): void
    {
        $jobs = $this->sendOrder();
        $this->asAgent('/jobs/lease');
        $this->ack($jobs['Kitchen printer'], 'failed', ['error' => 'connect: timed out']);

        $this->sendSecondBarTicket();
        $this->ack($jobs['Bar printer'], 'printed');
        $next = $this->asAgent('/jobs/lease')->json('jobs');

        $this->assertSame([$this->barPrinter->id], array_column($next, 'printer_id'), 'bar continues while the kitchen job waits to retry');
    }

    public function test_a_lost_agent_answer_makes_the_job_available_again_after_the_lease(): void
    {
        $jobs = $this->sendOrder();
        $this->asAgent('/jobs/lease');

        $this->travel(31)->seconds();
        $again = collect($this->asAgent('/jobs/lease')->json('jobs'))->firstWhere('id', $jobs['Kitchen printer']->id);

        $this->assertSame(2, $again['attempt']);
        $this->assertNotSame($jobs['Kitchen printer']->fresh()->lease_token, null);
    }

    // ── Results ──

    public function test_results_are_idempotent_and_must_carry_the_current_lease(): void
    {
        $jobs = $this->sendOrder();
        $this->asAgent('/jobs/lease');
        $job = $jobs['Kitchen printer'];
        $token = $job->fresh()->lease_token;

        $this->asAgent("/jobs/{$job->id}/ack", ['lease_token' => (string) Str::uuid(), 'result' => 'printed'])
            ->assertStatus(409)->assertJsonPath('code', 'lease_lost');
        $this->asAgent("/jobs/{$job->id}/ack", ['lease_token' => $token, 'result' => 'printed'])->assertOk();
        $this->asAgent("/jobs/{$job->id}/ack", ['lease_token' => $token, 'result' => 'printed'])->assertOk()->assertJsonPath('status', 'printed');
        $this->asAgent("/jobs/{$job->id}/ack", ['lease_token' => $token, 'result' => 'maybe'])->assertJsonValidationErrors('result');

        $this->assertNotNull($job->fresh()->printed_at);
    }

    public function test_failures_back_off_then_die_after_five_attempts_and_go_to_the_backup(): void
    {
        $jobs = $this->sendOrder();
        $kitchen = $jobs['Kitchen printer'];

        foreach ([5, 15, 30, 60] as $wait) {
            $this->assertContains($kitchen->id, array_column($this->asAgent('/jobs/lease')->json('jobs'), 'id'));
            $this->ack($kitchen, 'failed', ['error' => 'connect: timed out'])->assertOk()->assertJsonPath('status', 'queued');
            $this->assertNotContains($kitchen->id, array_column($this->asAgent('/jobs/lease')->json('jobs'), 'id'), 'waits before retrying');
            $this->travel($wait + 1)->seconds();
        }
        $this->asAgent('/jobs/lease');
        $this->ack($kitchen, 'failed', ['error' => 'connect: timed out'])->assertOk()->assertJsonPath('status', 'dead');

        $dead = $kitchen->fresh();
        $this->assertSame(5, $dead->attempts);
        $this->assertNotNull($dead->dead_at);
        $this->assertNotNull(AuditLog::where('action', 'print_job.dead')->where('entity_id', $dead->id)->first());

        // The kitchen printer's backup ("Spare") gets the same ticket, marked as re-routed.
        $copy = PrintJob::findOrFail($dead->rerouted_to_job_id);
        $this->assertSame($this->sparePrinter->id, $copy->printer_id);
        $this->assertSame($dead->payload, $copy->payload);
        $leased = collect($this->asAgent('/jobs/lease')->json('jobs'))->firstWhere('id', $copy->id);
        $this->assertSame('Kitchen printer', $leased['rerouted_from']);
    }

    public function test_an_unprintable_job_dies_at_once_and_is_never_lost_silently(): void
    {
        $jobs = $this->sendOrder();
        $this->asAgent('/jobs/lease');
        $this->ack($jobs['Bar printer'], 'failed', ['error' => 'cannot print: unknown type', 'retryable' => false])->assertJsonPath('status', 'dead');

        $alerts = $this->actingAs($this->ownerUser)->getJson('/api/alerts')->assertOk();
        $alerts->assertJsonPath('dead_jobs', 1);
        $this->getJson('/api/printers/health')->assertOk()->assertJsonPath('problems.0.id', $jobs['Bar printer']->id);
    }

    public function test_a_late_printed_answer_for_a_dead_job_is_recorded(): void
    {
        $jobs = $this->sendOrder();
        $this->asAgent('/jobs/lease');
        $job = $jobs['Bar printer'];
        $token = $job->fresh()->lease_token;
        $this->ack($job, 'failed', ['error' => 'x', 'retryable' => false]);

        $this->asAgent("/jobs/{$job->id}/ack", ['lease_token' => $token, 'result' => 'printed'])->assertOk()->assertJsonPath('status', 'printed');
        $this->assertNotNull(AuditLog::where('action', 'print_job.printed_late')->first());
    }

    // ── Staff actions on problem jobs ──

    public function test_a_dead_job_can_be_retried_moved_or_cancelled_by_the_right_people(): void
    {
        $jobs = $this->sendOrder();
        $this->asAgent('/jobs/lease');
        $bar = $jobs['Bar printer'];
        $this->ack($bar, 'failed', ['error' => 'paper', 'retryable' => false]);

        $waiter = $this->userWith(['orders.create'], 'Plain');
        $this->actingAs($waiter)->postJson("/api/print-jobs/{$bar->id}/retry")->assertForbidden();

        $manager = $this->userWith(['orders.reprint', 'printers.view_health'], 'Shift manager');
        $this->actingAs($manager)->postJson("/api/print-jobs/{$bar->id}/retry")->assertOk()->assertJsonPath('status', 'queued');
        $this->assertSame(0, $bar->fresh()->attempts);
        $this->postJson("/api/print-jobs/{$bar->id}/cancel")->assertForbidden();

        // Move it to the kitchen printer instead.
        $this->asAgent('/jobs/lease');
        $this->ack($bar, 'failed', ['error' => 'paper', 'retryable' => false]);
        $moved = $this->actingAs($manager)->postJson("/api/print-jobs/{$bar->id}/retry", ['printer_id' => $this->kitchenPrinter->id])->assertOk();
        $this->assertSame($this->kitchenPrinter->id, $moved->json('printer.id'));
        $this->assertSame('cancelled', $bar->fresh()->status);
        $this->postJson("/api/print-jobs/{$bar->id}/retry")->assertStatus(409);

        $this->actingAs($this->ownerUser)->postJson('/api/print-jobs/'.$moved->json('id').'/cancel')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertNotNull(AuditLog::where('action', 'print_job.cancelled')->first());
    }

    public function test_preview_shows_the_ticket_as_it_will_print(): void
    {
        $jobs = $this->sendOrder();
        $lines = $this->actingAs($this->ownerUser)->getJson("/api/print-jobs/{$jobs['Kitchen printer']->id}/preview")->assertOk()->json('lines');

        $this->assertContains('1 x Brochette', $lines);
        $this->assertSame(48, max(array_map('mb_strlen', array_filter($lines, fn ($l) => str_starts_with($l, '=')))));
    }

    // ── Test print ──

    public function test_test_print_queues_a_test_page_for_that_printer(): void
    {
        $this->actingAs($this->ownerUser)->postJson("/api/printers/{$this->barPrinter->id}/test-print")->assertCreated();
        $job = PrintJob::where('kind', 'test')->sole();
        $this->assertSame($this->barPrinter->id, $job->printer_id);
        $this->assertSame(32, $job->payload['chars_per_line']);

        $this->barPrinter->update(['active' => false]);
        $this->postJson("/api/printers/{$this->barPrinter->id}/test-print")->assertJsonValidationErrors('printer');
    }

    // ── Health-aware routing at Send ──

    public function test_send_uses_the_backup_when_the_main_printer_is_reported_down(): void
    {
        $this->asAgent('/heartbeat', ['printers' => [['printer_id' => $this->kitchenPrinter->id, 'state' => 'offline']]]);
        $jobs = $this->sendOrder();
        $this->assertArrayHasKey('Spare', $jobs);
        $this->assertArrayNotHasKey('Kitchen printer', $jobs);
    }

    public function test_an_old_health_report_is_not_trusted_and_both_down_still_queues_on_the_main_printer(): void
    {
        $this->asAgent('/heartbeat', ['printers' => [
            ['printer_id' => $this->kitchenPrinter->id, 'state' => 'offline'],
            ['printer_id' => $this->sparePrinter->id, 'state' => 'offline'],
        ]]);
        $jobs = $this->sendOrder();
        $this->assertArrayHasKey('Kitchen printer', $jobs, 'both down: wait on the main printer, never refuse the Send');

        PrintJob::query()->update(['status' => 'printed']);
        Order::query()->update(['status' => 'paid']);
        DiningTable::query()->update(['status' => 'free']);
        TableAssignment::query()->update(['ended_at' => now()]);
        $this->travel(2)->minutes();
        $this->assertArrayHasKey('Kitchen printer', $this->sendOrder(), 'stale report ignored');
    }

    public function test_alerts_flag_a_missing_print_service(): void
    {
        $this->actingAs($this->ownerUser)->getJson('/api/alerts')->assertJsonPath('agent_offline', true);
        $this->asAgent('/heartbeat');
        $this->actingAs($this->ownerUser)->getJson('/api/alerts')->assertJsonPath('agent_offline', false);
    }

    private function sendSecondKitchenTicket(): PrintJob
    {
        $orderId = $this->openOrder($this->ownerUser, $this->t2);
        $this->addLine($orderId, $this->isombe);
        $this->send($orderId)->assertCreated();

        return PrintJob::latest('id')->first();
    }

    private function sendSecondBarTicket(): PrintJob
    {
        $orderId = $this->openOrder($this->ownerUser, $this->t2);
        $this->addLine($orderId, $this->primus);
        $this->send($orderId)->assertCreated();

        return PrintJob::latest('id')->first();
    }
}
