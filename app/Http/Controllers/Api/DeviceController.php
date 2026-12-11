<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Device;
use App\Models\Printer;
use App\Services\AuditLogger;
use App\Services\Printing\CurrentDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POS devices. A logged-in device registers itself once and keeps a random key (shown only in this answer).
 * The key lets it use the print station during an internet outage (the agent learns the key's hash from the
 * cloud) and tells the cloud which device a request comes from, so the device's print settings apply.
 * Switching a device off is effective at once in the cloud and at the agent's next sync.
 */
class DeviceController extends Controller
{
    public function register(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $key = Str::random(48);
        $device = Device::create(['name' => $data['name'], 'key_hash' => hash('sha256', $key), 'registered_by' => $request->user()->id, 'active' => true]);
        $audit->record('device.registered', $device, after: ['name' => $device->name]);

        return response()->json(['id' => $device->id, 'name' => $device->name, 'key' => $key], 201);
    }

    /** The device this request comes from and its print settings. device: null when it is not registered (or switched off). */
    public function me(CurrentDevice $current): JsonResponse
    {
        $d = $current->device;

        return response()->json(['device' => $d ? ['id' => $d->id, 'name' => $d->name, ...$d->printSettings()] : null]);
    }

    public function index(): JsonResponse
    {
        $devices = Device::query()->with(['registrar:id,name', 'agent', 'receiptPrinter'])->orderByDesc('active')->orderBy('name')->get();

        return response()->json([
            'data' => $devices->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->name, 'active' => $d->active, 'registered_by' => $d->registrar?->name,
                'created_at' => $d->created_at->toIso8601String(), 'last_seen_at' => $d->last_seen_at?->toIso8601String(), ...$d->printSettings()]),
            // What a manager can choose from in the device's print settings.
            'stations' => Agent::query()->whereNull('revoked_at')->orderBy('name')->get()->map(fn (Agent $a) => ['id' => $a->id, 'name' => $a->name, 'online' => $a->isOnline()]),
            'printers' => Printer::query()->where('active', true)->orderByDesc('is_cashier')->orderBy('name')->get(['id', 'name', 'is_cashier']),
        ]);
    }

    /** Print settings of one device: name, cloud printing or the PC of a print station, and its receipt printer. */
    public function update(Request $request, Device $device, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'print_mode' => ['sometimes', Rule::in(Device::MODES)],
            'agent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('agents', 'id')->whereNull('revoked_at')],
            'receipt_printer_id' => ['sometimes', 'nullable', 'integer', Rule::exists('printers', 'id')->where('active', true)],
        ]);
        if (! $device->active) {
            throw ValidationException::withMessages(['print_mode' => __('pos.devices.switched_off')]);
        }

        $mode = $data['print_mode'] ?? $device->print_mode;
        $agentId = array_key_exists('agent_id', $data) ? $data['agent_id'] : $device->agent_id;
        if ($mode === Device::MODE_STATION && $agentId === null) {
            throw ValidationException::withMessages(['agent_id' => __('pos.devices.station_required')]);
        }
        if ($mode === Device::MODE_CLOUD) {
            $agentId = null; // cloud printing: the device is not a print station
        }

        $before = $device->only(['name', 'print_mode', 'agent_id', 'receipt_printer_id']);
        $device->fill([...array_intersect_key($data, array_flip(['name', 'receipt_printer_id'])), 'print_mode' => $mode, 'agent_id' => $agentId])->save();
        $after = $device->only(['name', 'print_mode', 'agent_id', 'receipt_printer_id']);
        if ($before !== $after) {
            $audit->record('device.updated', $device, $before, $after);
        }

        return response()->json(['id' => $device->id, 'name' => $device->name, ...$device->refresh()->printSettings()]);
    }

    public function revoke(Device $device, AuditLogger $audit): JsonResponse
    {
        if ($device->active) {
            $device->forceFill(['active' => false])->save();
            $audit->record('device.revoked', $device, ['active' => true], ['active' => false]);
        }

        return response()->json(['id' => $device->id, 'active' => false]);
    }
}
