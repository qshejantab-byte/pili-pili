<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PiliAgent\Agent;
use PiliAgent\Cloud\CloudClient;
use PiliAgent\Cloud\CloudException;
use PiliAgent\Logger;
use PiliAgent\Store\LocalStore;
use PiliAgent\Transport\ParallelSender;
use Tests\Agent\FakePrinter;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/**
 * The real agent code, talking to the real API routes, printing over real TCP to simulated printers.
 * This is the closest test to the venue short of physical printers (see docs/PRINT_AGENT.md).
 */
class PrintingEndToEndTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    private FakePrinter $kitchenSim;

    private FakePrinter $barSim;

    private FakePrinter $spareSim;

    private Agent $agent;

    private string $dbPath;

    private int $orderId;

    private User $waiterUser;

    private User $ownerUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();

        $this->kitchenSim = new FakePrinter;
        $this->barSim = new FakePrinter;
        $this->spareSim = new FakePrinter;
        $this->kitchenPrinter->update(['ip' => '127.0.0.1', 'port' => $this->kitchenSim->port]);
        $this->barPrinter->update(['ip' => '127.0.0.1', 'port' => $this->barSim->port]);
        $this->sparePrinter->update(['ip' => '127.0.0.1', 'port' => $this->spareSim->port]);

        $this->ownerUser = $owner = $this->owner();
        $token = $this->actingAs($owner)->postJson('/api/agents', ['name' => 'Venue PC'])->json('token');

        $this->dbPath = sys_get_temp_dir().'/pili-e2e-'.bin2hex(random_bytes(4)).'.sqlite';
        $cloud = new InProcessCloud(fn (string $uri, array $body) => $this->agentCall($token, $uri, $body));
        $this->agent = new Agent($cloud, new LocalStore($this->dbPath), new ParallelSender(connectTimeout: 1), new Logger(null), heartbeatSeconds: 3600);
        $this->agent->start();
        $this->agent->heartbeat();

        $waiter = $this->waiter(['orders.reprint'], $this->t1);
        $waiter->update(['name' => 'Alice']);
        $this->waiterUser = $waiter;
        $this->orderId = $this->openOrder($waiter, $this->t1);
    }

    protected function tearDown(): void
    {
        foreach ([$this->kitchenSim, $this->barSim, $this->spareSim] as $sim) {
            $sim->stop();
        }
        unset($this->agent);
        gc_collect_cycles();
        foreach ([$this->dbPath, $this->dbPath.'-wal', $this->dbPath.'-shm'] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function agentCall(string $token, string $uri, array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $response = $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])->withToken($token)->postJson($uri, $body);
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $response;
    }

    public function test_an_order_sent_from_a_phone_prints_on_the_right_printers_with_department_slips(): void
    {
        $this->addLine($this->orderId, $this->brochette, 2, ['note' => 'sans piment']);
        $this->addLine($this->orderId, $this->cake);
        $this->addLine($this->orderId, $this->primus, 3);
        $this->send($this->orderId)->assertCreated();

        $stats = $this->agent->tick();

        $this->assertSame(2, $stats['printed']);
        $this->assertSame(2, $stats['acked']);
        $this->assertSame(['printed'], PrintJob::pluck('status')->unique()->values()->all());

        [$kitchen] = $this->kitchenSim->received();
        $this->assertStringContainsString('KITCHEN', $kitchen);
        $this->assertStringContainsString('PASTRY', $kitchen);
        $this->assertSame(2, substr_count($kitchen, '(cut)'), 'Kitchen and Pastry each get their own slip');
        $this->assertStringContainsString('2 x Brochette', $kitchen);
        $this->assertStringContainsString('> sans piment', $kitchen);
        $this->assertStringContainsString('Waiter: Alice', $kitchen);

        [$bar] = $this->barSim->received();
        $this->assertStringContainsString('3 x Primus', $bar);
        $this->assertStringNotContainsString('Brochette', $bar);
        $this->assertSame([], $this->spareSim->received(0.1));
    }

    public function test_reprints_keep_their_copy_number_and_the_original_content(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $batchId = $this->send($this->orderId)->json('batch_id');
        $this->agent->tick();

        $this->actingAs($this->waiterUser)->postJson("/api/orders/{$this->orderId}/batches/{$batchId}/reprint")->assertCreated();
        $this->actingAs($this->waiterUser)->postJson("/api/orders/{$this->orderId}/batches/{$batchId}/reprint")->assertCreated();
        $this->agent->tick();
        $this->agent->tick();

        $tickets = $this->kitchenSim->received();
        $this->assertCount(3, $tickets);
        $this->assertStringNotContainsString('COPY', $tickets[0]);
        $this->assertStringContainsString('COPY 1', $tickets[1]);
        $this->assertStringContainsString('COPY 2', $tickets[2]);
        $strip = fn (string $t) => preg_replace('/^.*COPY.*$\n?/m', '', $t);
        $this->assertSame($strip($tickets[0]), $strip($tickets[2]), 'same ticket apart from the COPY line');
    }

    public function test_a_dead_kitchen_printer_ends_up_on_the_backup_and_the_bar_is_never_held_up(): void
    {
        $this->kitchenSim->stop(); // the kitchen printer is switched off
        $this->addLine($this->orderId, $this->brochette);
        $this->addLine($this->orderId, $this->primus);
        $this->send($this->orderId)->assertCreated();

        $this->agent->tick();
        $this->assertCount(1, $this->barSim->received(), 'bar printed straight away');

        foreach ([5, 15, 30, 60] as $wait) {
            $this->travel($wait + 1)->seconds();
            $this->agent->tick();
        }

        $kitchenJob = PrintJob::where('printer_id', $this->kitchenPrinter->id)->sole();
        $this->assertSame('dead', $kitchenJob->status);
        $this->assertSame(5, $kitchenJob->attempts);
        $this->assertNotNull(AuditLog::where('action', 'print_job.dead')->first());

        $this->agent->tick(); // the backup copy is printed
        [$spare] = $this->spareSim->received();
        $this->assertStringContainsString('PRINTED HERE INSTEAD OF Kitchen printer', $spare);
        $this->assertStringContainsString('1 x Brochette', $spare);
        $this->assertSame('printed', PrintJob::where('printer_id', $this->sparePrinter->id)->sole()->status);
    }

    public function test_paying_at_the_till_prints_the_bill_and_then_the_receipt(): void
    {
        $tillSim = new FakePrinter;
        Printer::create(['name' => 'Till', 'ip' => '127.0.0.1', 'port' => $tillSim->port, 'paper_mm' => 58, 'is_cashier' => true]);
        Setting::current()->update(['service_charge_enabled' => true, 'service_charge_percent' => 10]);

        // All staff actions first; then the agent prints (one ticket per printer per cycle).

        $this->addLine($this->orderId, $this->brochette, 2);
        $this->send($this->orderId)->assertCreated();
        $cashier = $this->userWith(['tables.view_all', 'orders.view_all', 'bills.print', 'payments.take', 'shifts.open_own'], 'Cashier');
        $this->actingAs($cashier)->postJson('/api/shifts', ['opening_float' => 0])->assertCreated();
        $billId = $this->postJson("/api/orders/{$this->orderId}/bills", ['client_uuid' => (string) Str::uuid()])->assertCreated()->json('bills.0.id');
        $this->postJson("/api/bills/{$billId}/payments", [
            'client_uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 7_700, 'tendered' => 10_000,
        ])->assertCreated();
        $this->agent->tick(); // kitchen ticket and bill
        $this->agent->tick(); // receipt

        [$bill, $receipt] = $tillSim->received();
        $this->assertStringContainsString('BILL', $bill);
        $this->assertMatchesRegularExpression('/^TO PAY +7,700 RWF$/m', $bill);
        $this->assertStringContainsString('RECEIPT', $receipt);
        $this->assertMatchesRegularExpression('/^TOTAL +7,700 RWF$/m', $receipt);
        $this->assertMatchesRegularExpression('/^CHANGE +2,300 RWF$/m', $receipt);
        $this->assertSame(['printed'], PrintJob::whereIn('kind', ['bill', 'receipt'])->pluck('status')->unique()->values()->all());
        $tillSim->stop();
    }

    public function test_a_test_page_requested_from_the_printers_screen_prints(): void
    {
        $this->actingAs($this->ownerUser)->postJson("/api/printers/{$this->barPrinter->id}/test-print")->assertCreated();
        $this->agent->tick();

        [$page] = $this->barSim->received();
        $this->assertStringContainsString('TEST PRINT', $page);
        $this->assertStringContainsString('12345678901234567890123456789012', $page, '58 mm ruler');
        $this->assertStringContainsString('é è ê à â ç', $page, 'accents survive the PC858 round trip');
    }

    public function test_heartbeat_marks_a_switched_off_printer_down_and_send_uses_the_backup(): void
    {
        $this->kitchenSim->stop();
        $this->agent->heartbeat();
        $this->assertSame('offline', $this->kitchenPrinter->status()->value('state'));

        $this->actingAs($this->waiterUser);
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId)->assertCreated();
        $this->agent->tick();

        $this->assertCount(1, $this->spareSim->received());
    }
}

/** CloudClient backed by the Laravel test client: real routes, middleware and database. */
final class InProcessCloud implements CloudClient
{
    /** @param \Closure(string, array): TestResponse $post */
    public function __construct(private readonly \Closure $post) {}

    public function heartbeat(array $report): array
    {
        return $this->call('/api/agent/heartbeat', $report);
    }

    public function lease(int $max): array
    {
        return $this->call('/api/agent/jobs/lease', ['max' => $max])['jobs'];
    }

    public function ack(int $jobId, array $body): array
    {
        return $this->call("/api/agent/jobs/{$jobId}/ack", $body);
    }

    /** Offline sync (phase 7) is covered by OfflineSyncTest and the agent's OfflineTest; not used here. */
    public function snapshot(): array
    {
        throw new CloudException('not used in this test', 501);
    }

    public function pushOperations(array $operations, array $stats): array
    {
        throw new CloudException('not used in this test', 501);
    }

    private function call(string $uri, array $body): array
    {
        $response = ($this->post)($uri, $body);
        if ($response->status() >= 400) {
            throw new CloudException((string) $response->json('message'), $response->status(), $response->json('code'));
        }

        return $response->json();
    }
}
