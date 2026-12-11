<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Printer;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/** Printers over the network, USB or Bluetooth on a print-service PC, and Bluetooth/USB on a phone or tablet. */
class PrinterConnectionsTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    private User $ownerUser;

    /** @var array<string, array{agent: Agent, token: string}> */
    private array $agents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
        $this->ownerUser = $this->owner();
        foreach (['Bar PC', 'Kitchen PC'] as $name) {
            $created = $this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => $name])->assertCreated();
            $this->agents[$name] = ['agent' => Agent::findOrFail($created->json('agent.id')), 'token' => $created->json('token')];
        }
    }

    private function asAgent(string $name, string $uri, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $response = $this->flushHeaders()->withHeaders(['Accept' => 'application/json'])
            ->withToken($this->agents[$name]['token'])->postJson("/api/agent{$uri}", $body);
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $response;
    }

    private function agentId(string $name): int
    {
        return $this->agents[$name]['agent']->id;
    }

    private function sendToBar(): PrintJob
    {
        $waiter = $this->waiter([], $this->t1);
        $orderId = $this->openOrder($waiter, $this->t1);
        $this->addLine($orderId, $this->primus);
        $this->send($orderId)->assertCreated();

        return PrintJob::latest('id')->firstOrFail();
    }

    // ── Setting up printers ──

    public function test_a_usb_printer_on_a_print_service_pc_needs_its_windows_name_and_the_pc(): void
    {
        $this->actingAs($this->ownerUser)->postJson('/api/printers', ['name' => 'Bar USB', 'transport' => 'usb_spooler', 'paper_mm' => 80])
            ->assertUnprocessable()->assertJsonValidationErrors(['address', 'agent_id']);

        $printer = $this->postJson('/api/printers', [
            'name' => 'Bar USB', 'transport' => 'usb_spooler', 'address' => 'XP-80C (copy 1)', 'agent_id' => $this->agentId('Bar PC'), 'paper_mm' => 80,
        ])->assertCreated()->assertJsonPath('location', 'USB: XP-80C (copy 1)')->assertJsonPath('ip', null)->assertJsonPath('agent.name', 'Bar PC');

        // The same Windows printer twice on one PC is refused; on another PC it is a different printer.
        $this->postJson('/api/printers', ['name' => 'Again', 'transport' => 'usb_spooler', 'address' => 'XP-80C (copy 1)', 'agent_id' => $this->agentId('Bar PC'), 'paper_mm' => 80])
            ->assertUnprocessable()->assertJsonValidationErrors('address');
        $this->postJson('/api/printers', ['name' => 'Kitchen USB', 'transport' => 'usb_spooler', 'address' => 'XP-80C (copy 1)', 'agent_id' => $this->agentId('Kitchen PC'), 'paper_mm' => 80])
            ->assertCreated();

        $this->assertSame('usb_spooler', Printer::find($printer->json('id'))->transport);
    }

    public function test_a_bluetooth_printer_on_a_pc_is_a_com_port(): void
    {
        $this->actingAs($this->ownerUser)->postJson('/api/printers', [
            'name' => 'Terrace BT', 'transport' => 'bluetooth_serial', 'address' => 'Bluetooth printer', 'agent_id' => $this->agentId('Bar PC'), 'paper_mm' => 58,
        ])->assertUnprocessable()->assertJsonValidationErrors('address');

        $this->postJson('/api/printers', [
            'name' => 'Terrace BT', 'transport' => 'bluetooth_serial', 'address' => 'com7', 'agent_id' => $this->agentId('Bar PC'), 'paper_mm' => 58,
        ])->assertCreated()->assertJsonPath('address', 'COM7')->assertJsonPath('location', 'Bluetooth: COM7');

        $this->postJson('/api/printers', [
            'name' => 'Till USB-COM', 'transport' => 'usb_serial', 'address' => 'COM3', 'baud_rate' => 115200, 'agent_id' => $this->agentId('Bar PC'), 'paper_mm' => 80,
        ])->assertCreated()->assertJsonPath('baud_rate', 115200);
        $this->postJson('/api/printers', [
            'name' => 'Odd speed', 'transport' => 'usb_serial', 'address' => 'COM4', 'baud_rate' => 1234, 'agent_id' => $this->agentId('Bar PC'), 'paper_mm' => 80,
        ])->assertUnprocessable()->assertJsonValidationErrors('baud_rate');
    }

    public function test_a_revoked_print_service_cannot_own_a_printer(): void
    {
        $this->actingAs($this->ownerUser)->postJson("/api/agents/{$this->agentId('Kitchen PC')}/revoke")->assertOk();

        $this->postJson('/api/printers', ['name' => 'Old', 'transport' => 'usb_serial', 'address' => 'COM3', 'agent_id' => $this->agentId('Kitchen PC'), 'paper_mm' => 80])
            ->assertUnprocessable()->assertJsonValidationErrors('agent_id');
    }

    public function test_changing_a_printer_to_bluetooth_clears_the_network_address_and_back_again(): void
    {
        $this->actingAs($this->ownerUser)->patchJson("/api/printers/{$this->barPrinter->id}", [
            'transport' => 'bluetooth_serial', 'address' => 'COM5', 'agent_id' => $this->agentId('Bar PC'),
        ])->assertOk();
        $bar = $this->barPrinter->fresh();
        $this->assertSame(['bluetooth_serial', null, 'COM5'], [$bar->transport, $bar->ip, $bar->address]);

        // Editing only the name keeps the connection.
        $this->patchJson("/api/printers/{$bar->id}", ['name' => 'Bar BT'])->assertOk();
        $this->assertSame('COM5', $bar->fresh()->address);

        $this->patchJson("/api/printers/{$bar->id}", ['transport' => 'network'])->assertUnprocessable()->assertJsonValidationErrors('ip');
        $this->patchJson("/api/printers/{$bar->id}", ['transport' => 'network', 'ip' => '10.0.0.22'])->assertOk();
        $bar = $bar->fresh();
        $this->assertSame([null, null, '10.0.0.22'], [$bar->address, $bar->agent_id, $bar->ip]);
    }

    public function test_a_phone_printer_needs_no_address(): void
    {
        $this->actingAs($this->ownerUser)->postJson('/api/printers', ['name' => 'Waiter BLE', 'transport' => 'web_bluetooth', 'paper_mm' => 58, 'ip' => '10.0.0.50'])
            ->assertCreated()->assertJsonPath('ip', null)->assertJsonPath('agent_id', null)->assertJsonPath('location', 'Bluetooth (phone/tablet)');
    }

    // ── Which print service prints what ──

    public function test_a_usb_or_bluetooth_printer_is_printed_only_by_the_pc_it_is_connected_to(): void
    {
        $this->barPrinter->update(['transport' => 'usb_spooler', 'ip' => null, 'address' => 'XP-58', 'agent_id' => $this->agentId('Bar PC')]);
        $job = $this->sendToBar();

        $this->asAgent('Kitchen PC', '/jobs/lease')->assertOk()->assertJsonCount(0, 'jobs');
        $lease = $this->asAgent('Bar PC', '/jobs/lease')->assertOk()->assertJsonCount(1, 'jobs');

        $this->assertSame($job->id, $lease->json('jobs.0.id'));
        $this->assertSame(['usb_spooler', 'XP-58', null], [$lease->json('jobs.0.printer.transport'), $lease->json('jobs.0.printer.address'), $lease->json('jobs.0.printer.ip')]);
    }

    public function test_the_heartbeat_lists_only_the_printers_that_pc_prints(): void
    {
        $this->barPrinter->update(['transport' => 'bluetooth_serial', 'ip' => null, 'address' => 'COM5', 'agent_id' => $this->agentId('Bar PC')]);
        Printer::create(['name' => 'Phone', 'transport' => 'web_bluetooth', 'paper_mm' => 58]);

        $bar = collect($this->asAgent('Bar PC', '/heartbeat')->assertOk()->json('printers'))->pluck('name')->sort()->values()->all();
        $kitchen = collect($this->asAgent('Kitchen PC', '/heartbeat')->assertOk()->json('printers'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Bar printer', 'Kitchen printer', 'Spare'], $bar);
        $this->assertSame(['Kitchen printer', 'Spare'], $kitchen);
    }

    public function test_the_offline_snapshot_says_which_printers_this_pc_can_reach(): void
    {
        $this->barPrinter->update(['transport' => 'usb_serial', 'ip' => null, 'address' => 'COM3', 'agent_id' => $this->agentId('Bar PC')]);
        $this->app['auth']->forgetGuards();
        $printers = fn (string $name) => collect($this->flushHeaders()->withToken($this->agents[$name]['token'])->getJson('/api/agent/sync/snapshot')->assertOk()->json('printers'))
            ->pluck('here', 'name')->all();

        $this->assertTrue($printers('Bar PC')['Bar printer']);
        $this->app['auth']->forgetGuards();
        $this->assertFalse($printers('Kitchen PC')['Bar printer']);
        $this->assertTrue($printers('Kitchen PC')['Kitchen printer']);
    }

    // ── Phone / tablet printers ──

    private function phonePrinter(): Printer
    {
        $printer = Printer::create(['name' => 'Bar phone printer', 'transport' => 'web_bluetooth', 'paper_mm' => 58]);
        $this->bar->update(['printer_id' => $printer->id]);
        PrinterStatus::create(['printer_id' => $printer->id, 'state' => 'online', 'checked_at' => now()]);

        return $printer;
    }

    public function test_a_phone_prints_its_printer_tickets_as_ready_made_bytes(): void
    {
        $printer = $this->phonePrinter();
        $job = $this->sendToBar();
        $this->assertSame($printer->id, $job->printer_id);

        // Never handed to a print service.
        $this->asAgent('Bar PC', '/jobs/lease')->assertOk()->assertJsonCount(0, 'jobs');

        $device = $this->userWith(['printers.device'], 'Bar staff');
        $this->actingAs($device)->getJson('/api/device-printers')->assertOk()->assertJsonPath('data.0.name', 'Bar phone printer')->assertJsonPath('data.0.waiting', 1);

        $lease = $this->postJson("/api/device-printers/{$printer->id}/lease", ['state' => 'online'])->assertOk();
        $this->assertSame($job->id, $lease->json('job.id'));
        $bytes = base64_decode($lease->json('job.bytes'));
        $this->assertStringStartsWith("\x1B@", $bytes, 'ESC/POS initialise');
        $this->assertStringContainsString('Primus', $bytes);

        // One ticket at a time: the next ask gets nothing while this one is out.
        $this->postJson("/api/device-printers/{$printer->id}/lease", ['state' => 'online'])->assertOk()->assertJsonPath('job', null);

        $this->postJson("/api/device-printers/{$printer->id}/jobs/{$job->id}/ack", ['lease_token' => $lease->json('job.lease_token'), 'result' => 'printed'])
            ->assertOk()->assertJsonPath('status', 'printed');
        $this->assertSame($device->id, $job->fresh()->leased_by_user);
    }

    public function test_a_failed_phone_print_is_retried_like_any_ticket(): void
    {
        $printer = $this->phonePrinter();
        $job = $this->sendToBar();
        $device = $this->userWith(['printers.device'], 'Bar staff');

        $lease = $this->actingAs($device)->postJson("/api/device-printers/{$printer->id}/lease", ['state' => 'online'])->json('job');
        $this->postJson("/api/device-printers/{$printer->id}/jobs/{$job->id}/ack", ['lease_token' => $lease['lease_token'], 'result' => 'failed', 'error' => 'GATT write failed'])
            ->assertOk()->assertJsonPath('status', 'queued');
        $this->assertSame('GATT write failed', $job->fresh()->last_error);
    }

    public function test_a_disconnected_phone_reports_the_printer_down_and_gets_no_ticket(): void
    {
        $printer = $this->phonePrinter();
        $this->sendToBar();
        $device = $this->userWith(['printers.device'], 'Bar staff');

        $this->actingAs($device)->postJson("/api/device-printers/{$printer->id}/lease", ['state' => 'offline', 'detail' => 'Bluetooth disconnected'])
            ->assertOk()->assertJsonPath('job', null);
        $this->assertSame('offline', $printer->status()->first()->state);
    }

    public function test_a_phone_printer_nobody_reported_lately_sends_new_tickets_to_its_backup(): void
    {
        $printer = $this->phonePrinter();
        $printer->update(['fallback_printer_id' => $this->sparePrinter->id]);
        PrinterStatus::where('printer_id', $printer->id)->update(['checked_at' => now()->subMinutes(10)]);

        $this->assertSame($this->sparePrinter->id, $this->sendToBar()->printer_id);
    }

    public function test_phone_printing_needs_the_permission_and_a_phone_printer(): void
    {
        $printer = $this->phonePrinter();
        $this->actingAs($this->userWith(['orders.send'], 'No device'))->postJson("/api/device-printers/{$printer->id}/lease", ['state' => 'online'])->assertForbidden();

        $device = $this->userWith(['printers.device'], 'Bar staff');
        $this->actingAs($device)->postJson("/api/device-printers/{$this->kitchenPrinter->id}/lease", ['state' => 'online'])->assertNotFound();
    }

    public function test_another_user_cannot_answer_for_a_ticket_held_by_a_phone(): void
    {
        $printer = $this->phonePrinter();
        $job = $this->sendToBar();
        $lease = $this->actingAs($this->userWith(['printers.device'], 'Bar staff'))->postJson("/api/device-printers/{$printer->id}/lease", ['state' => 'online'])->json('job');

        $this->actingAs($this->userWith(['printers.device'], 'Other staff'))
            ->postJson("/api/device-printers/{$printer->id}/jobs/{$job->id}/ack", ['lease_token' => $lease['lease_token'], 'result' => 'printed'])
            ->assertStatus(409);
    }

    public function test_a_print_service_reports_the_printers_found_on_its_pc(): void
    {
        $devices = [
            'printers' => [['name' => 'POS58 Printer', 'driver' => 'POS58ENG', 'port' => 'USB001', 'via' => 'usb', 'status' => 'Normal']],
            'ports' => [['port' => 'com7', 'via' => 'bluetooth', 'name' => 'MPT-II_3054', 'address' => '86677AA43054']],
            'found_at' => '2026-12-09T14:00:00+00:00',
        ];
        $this->asAgent('Bar PC', '/heartbeat', ['version' => '1.7.0', 'devices' => $devices])->assertOk()->assertJsonPath('find_devices', false);

        $bar = collect($this->actingAs($this->ownerUser)->getJson('/api/agents')->assertOk()->json('data'))->firstWhere('name', 'Bar PC');
        $this->assertSame('POS58 Printer', $bar['devices']['printers'][0]['name']);
        $this->assertSame('COM7', $bar['devices']['ports'][0]['port']);
        $this->assertNotNull($bar['devices']['found_at']);
        $this->assertFalse($bar['devices']['looking']);

        // A heartbeat without a list (an older agent, or not on Windows) keeps the last one.
        $this->asAgent('Bar PC', '/heartbeat', ['version' => '1.6.0'])->assertOk();
        $this->assertSame('POS58 Printer', Agent::find($this->agentId('Bar PC'))->devices['printers'][0]['name']);
    }

    public function test_find_printers_asks_the_print_service_to_look_again_until_it_answers(): void
    {
        $empty = ['printers' => [], 'ports' => []];
        $this->actingAs($this->ownerUser)->postJson("/api/agents/{$this->agentId('Bar PC')}/find-devices")->assertOk()
            ->assertJsonPath('agent.devices.looking', true);

        $this->asAgent('Kitchen PC', '/heartbeat', [])->assertOk()->assertJsonPath('find_devices', false);
        $this->asAgent('Bar PC', '/heartbeat', ['devices' => $empty])->assertOk()->assertJsonPath('find_devices', true);
        $this->asAgent('Bar PC', '/heartbeat', ['devices' => $empty])->assertOk()->assertJsonPath('find_devices', true);
        $this->asAgent('Bar PC', '/heartbeat', ['devices' => $empty + ['answer' => true]])->assertOk();

        $this->assertNull(Agent::find($this->agentId('Bar PC'))->devices_requested_at);
        $this->asAgent('Bar PC', '/heartbeat', ['devices' => $empty])->assertOk()->assertJsonPath('find_devices', false);
    }

    public function test_only_printer_managers_can_ask_and_bad_lists_are_refused(): void
    {
        $waiter = $this->waiter();
        $this->actingAs($waiter)->postJson("/api/agents/{$this->agentId('Bar PC')}/find-devices")->assertForbidden();
        $this->actingAs($waiter)->getJson('/api/agents')->assertForbidden();

        $this->asAgent('Bar PC', '/heartbeat', ['devices' => ['printers' => [], 'ports' => [['port' => 'LPT1', 'via' => 'usb']]]])->assertUnprocessable();
        $this->asAgent('Bar PC', '/heartbeat', ['devices' => ['printers' => [['driver' => 'no name']], 'ports' => []]])->assertUnprocessable();
    }
}
