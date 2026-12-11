<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Services\Printing\PrintQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Endpoints used only by the Local Agent (token auth, outbound calls from the venue). */
class AgentApiController extends Controller
{
    public const POLL_SECONDS = 1.5;

    public const HEARTBEAT_SECONDS = 15;

    public function __construct(private readonly PrintQueue $queue) {}

    public function heartbeat(Request $request): JsonResponse
    {
        $report = $request->validate([
            'version' => ['nullable', 'string', 'max:20'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'outbox_pending' => ['nullable', 'integer', 'min:0'],
            'offline_pending' => ['nullable', 'integer', 'min:0'],
            'offline_failed' => ['nullable', 'integer', 'min:0'],
            'offline_oldest_date' => ['nullable', 'date_format:Y-m-d'],
            'printers' => ['sometimes', 'array', 'max:100'],
            'printers.*.printer_id' => ['required', 'integer'],
            'printers.*.state' => ['required', Rule::in(['online', 'offline', 'paper_out', 'unknown'])],
            'printers.*.detail' => ['nullable', 'string', 'max:500'],
            'printers.*.latency_ms' => ['nullable', 'integer', 'min:0'],
            // What the print service found on its PC (agent 1.7.0+): printers installed in Windows, COM ports.
            'devices' => ['sometimes', 'array'],
            'devices.printers' => ['sometimes', 'array', 'max:50'],
            'devices.printers.*.name' => ['required', 'string', 'max:120'],
            'devices.printers.*.driver' => ['nullable', 'string', 'max:120'],
            'devices.printers.*.port' => ['nullable', 'string', 'max:120'],
            'devices.printers.*.via' => ['nullable', 'string', 'max:20'],
            'devices.printers.*.status' => ['nullable', 'string', 'max:40'],
            'devices.ports' => ['sometimes', 'array', 'max:50'],
            'devices.ports.*.port' => ['required', 'string', 'regex:/^COM[1-9][0-9]{0,2}$/i'],
            'devices.ports.*.via' => ['required', Rule::in(['usb', 'bluetooth'])],
            'devices.ports.*.name' => ['nullable', 'string', 'max:120'],
            'devices.ports.*.address' => ['nullable', 'string', 'max:40'],
            'devices.answer' => ['sometimes', 'boolean'],
        ]);
        $agent = $request->user();
        $findNow = $agent->devices_requested_at !== null;
        $this->queue->heartbeat($agent, $report, $request->ip());

        return response()->json([
            // A manager pressed "Find printers": look again now (cleared when the new list arrives).
            'find_devices' => $findNow,
            // Only the printers this print service prints (network, and USB/Bluetooth on its own PC).
            'printers' => PrintQueue::printersFor($request->user())->get()->map(fn (Printer $p) => $p->forAgent())->values(),
            'poll_seconds' => self::POLL_SECONDS,
            'heartbeat_seconds' => self::HEARTBEAT_SECONDS,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function lease(Request $request): JsonResponse
    {
        $max = (int) ($request->validate(['max' => ['sometimes', 'integer', 'between:1,50']])['max'] ?? 20);
        $jobs = $this->queue->lease($request->user(), $max)->load('printer');

        $origins = PrintJob::query()->whereKey($jobs->pluck('origin_job_id')->filter()->all())
            ->with('printer:id,name')->get()->keyBy('id');
        $reroutedFrom = $jobs->mapWithKeys(fn (PrintJob $j) => [$j->id => $origins->get((int) $j->origin_job_id)?->printer->name]);

        return response()->json(['jobs' => $jobs->map(fn (PrintJob $j) => [
            'id' => $j->id,
            'printer_id' => $j->printer_id,
            'kind' => $j->kind,
            'lease_token' => $j->lease_token,
            'lease_until' => $j->lease_until->toIso8601String(),
            'attempt' => $j->attempts,
            'payload' => $j->payload,
            'printer' => $j->printer->forAgent(),
            'rerouted_from' => $reroutedFrom[$j->id] ?? null,
        ])->values()]);
    }

    public function ack(Request $request, PrintJob $job): JsonResponse
    {
        $answer = $request->validate([
            'lease_token' => ['required', 'uuid'],
            'result' => ['required', Rule::in(['printed', 'failed'])],
            'error' => ['nullable', 'string', 'max:500'],
            'retryable' => ['sometimes', 'boolean'],
        ]);
        $job = $this->queue->acknowledge($job, $answer);

        return response()->json(['id' => $job->id, 'status' => $job->status]);
    }
}
