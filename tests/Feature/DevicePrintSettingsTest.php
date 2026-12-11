<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/** Print settings per device: cloud printing or the PC of a print station, and the device's own receipt printer. */
class DevicePrintSettingsTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private User $ownerUser;

    private Printer $barTill;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->ownerUser = $this->owner();
        $this->barTill = Printer::create(['name' => 'Bar till', 'ip' => '10.0.0.77', 'paper_mm' => 80, 'is_cashier' => true]);
    }

    /** @return array{0: Device, 1: string} the device and its X-Pili-Device header */
    private function registerDevice(User $as, string $name = 'Tablet 1'): array
    {
        $res = $this->actingAs($as)->postJson('/api/devices', ['name' => $name])->assertCreated();

        return [Device::findOrFail($res->json('id')), $res->json('id').'.'.$res->json('key')];
    }

    private function station(string $name = 'Bar PC'): Agent
    {
        return Agent::findOrFail($this->actingAs($this->ownerUser)->postJson('/api/agents', ['name' => $name])->assertCreated()->json('agent.id'));
    }

    private function asDevice(?string $header): static
    {
        $this->flushHeaders()->withHeaders(['Referer' => 'http://localhost', 'Accept' => 'application/json']);

        return $header === null ? $this : $this->withHeader('X-Pili-Device', $header);
    }

    public function test_a_device_reads_its_own_settings_and_a_wrong_key_is_ignored(): void
    {
        [$device, $header] = $this->registerDevice($this->waiterUser);

        $this->asDevice($header)->actingAs($this->waiterUser)->getJson('/api/devices/me')->assertOk()
            ->assertJsonPath('device.id', $device->id)->assertJsonPath('device.print_mode', 'cloud')
            ->assertJsonPath('device.station', null)->assertJsonPath('device.receipt_printer', null);
        $this->assertNotNull($device->fresh()->last_seen_at);

        $this->asDevice($device->id.'.'.str_repeat('a', 48))->getJson('/api/devices/me')->assertOk()->assertJsonPath('device', null);
        $this->asDevice(null)->getJson('/api/devices/me')->assertOk()->assertJsonPath('device', null);
    }

    public function test_bills_and_receipts_print_on_the_receipt_printer_of_the_device(): void
    {
        [$device, $header] = $this->registerDevice($this->waiterUser);
        $this->asDevice(null)->actingAs($this->ownerUser)->patchJson("/api/devices/{$device->id}", ['receipt_printer_id' => $this->barTill->id])->assertOk()
            ->assertJsonPath('receipt_printer.name', 'Bar till');

        // From the device: its own printer. Without the header: the venue default (first cashier printer).
        $this->asDevice($header)->actingAs($this->waiterUser)->billOrder($this->sentOrder())->assertCreated();
        $this->assertSame($this->barTill->id, PrintJob::where('kind', 'bill')->latest('id')->first()->printer_id);

        $this->asDevice(null)->actingAs($this->waiterUser)->billOrder($this->sentOrder())->assertCreated();
        $this->assertSame($this->cashierPrinter->id, PrintJob::where('kind', 'bill')->latest('id')->first()->printer_id);

        // A printer chosen on the till still wins over the device's printer.
        $this->asDevice($header)->actingAs($this->waiterUser)->billOrder($this->sentOrder(), ['printer_id' => $this->cashierPrinter->id])->assertCreated();
        $this->assertSame($this->cashierPrinter->id, PrintJob::where('kind', 'bill')->latest('id')->first()->printer_id);

        // The device's printer switched off: the venue default is used, nothing fails.
        $this->barTill->update(['active' => false]);
        $this->asDevice($header)->actingAs($this->waiterUser)->billOrder($this->sentOrder())->assertCreated();
        $this->assertSame($this->cashierPrinter->id, PrintJob::where('kind', 'bill')->latest('id')->first()->printer_id);
    }

    public function test_a_device_is_cloud_printing_or_the_pc_of_one_print_station(): void
    {
        [$device] = $this->registerDevice($this->waiterUser);
        $station = $this->station();
        $this->asDevice(null)->actingAs($this->ownerUser);

        $this->patchJson("/api/devices/{$device->id}", ['print_mode' => 'station'])->assertUnprocessable()->assertJsonValidationErrors('agent_id');
        $this->patchJson("/api/devices/{$device->id}", ['print_mode' => 'station', 'agent_id' => $station->id, 'name' => 'Bar PC till'])->assertOk()
            ->assertJsonPath('print_mode', 'station')->assertJsonPath('station.name', 'Bar PC')->assertJsonPath('name', 'Bar PC till');
        $this->assertNotNull(AuditLog::where('action', 'device.updated')->first());

        $list = $this->getJson('/api/devices')->assertOk();
        $this->assertSame('Bar PC', collect($list->json('data'))->firstWhere('id', $device->id)['station']['name']);
        $this->assertSame([$station->id], array_column($list->json('stations'), 'id'));

        // Back to cloud printing: the device is no longer a print station.
        $this->patchJson("/api/devices/{$device->id}", ['print_mode' => 'cloud'])->assertOk()->assertJsonPath('station', null);
        $this->assertNull($device->fresh()->agent_id);

        // A removed print station cannot be chosen.
        $this->postJson("/api/agents/{$station->id}/revoke")->assertOk();
        $this->patchJson("/api/devices/{$device->id}", ['print_mode' => 'station', 'agent_id' => $station->id])->assertUnprocessable()->assertJsonValidationErrors('agent_id');
    }

    public function test_only_managers_change_print_settings_and_a_switched_off_device_is_not_recognised(): void
    {
        [$device, $header] = $this->registerDevice($this->waiterUser);

        $this->asDevice(null)->actingAs($this->waiterUser)->patchJson("/api/devices/{$device->id}", ['print_mode' => 'cloud'])->assertForbidden();

        $this->actingAs($this->ownerUser)->postJson("/api/devices/{$device->id}/revoke")->assertOk();
        $this->patchJson("/api/devices/{$device->id}", ['receipt_printer_id' => $this->barTill->id])->assertUnprocessable();
        $this->asDevice($header)->actingAs($this->waiterUser)->getJson('/api/devices/me')->assertOk()->assertJsonPath('device', null);
    }
}
