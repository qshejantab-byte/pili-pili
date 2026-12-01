<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * POS devices allowed to use the venue agent during an internet outage. A logged-in device registers itself
 * once and keeps a random key (shown only in this answer); the agent learns the key's hash from the cloud.
 * Switching a device off is effective at the agent's next sync.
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

    public function index(): JsonResponse
    {
        return response()->json(['data' => Device::query()->with('registrar:id,name')->orderByDesc('active')->orderBy('name')->get()
            ->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->name, 'active' => $d->active, 'registered_by' => $d->registrar?->name,
                'created_at' => $d->created_at->toIso8601String(), 'last_seen_at' => $d->last_seen_at?->toIso8601String()])]);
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
