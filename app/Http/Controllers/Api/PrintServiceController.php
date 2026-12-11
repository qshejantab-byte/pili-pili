<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Printer;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Services\AuditLogger;
use App\Services\Printing\PrintQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PiliAgent\EscPos\TextPreview;
use PiliAgent\EscPos\TicketComposer;

/** Managing print services, printer health, alerts and problem jobs, from the staff app. */
class PrintServiceController extends Controller
{
    /** A queued ticket waiting longer than this is shown as a problem. */
    public const STUCK_SECONDS = 120;

    public function __construct(
        private readonly PrintQueue $queue,
        private readonly AuditLogger $audit,
    ) {}

    // ── Print stations (agents) ──

    public function agents(): JsonResponse
    {
        return response()->json([
            'data' => Agent::query()->orderBy('name')->get()->map(fn (Agent $a) => $this->presentAgent($a)),
            // The Windows installer, if it was built and copied to the server (agent/installer/build-installer.ps1).
            'installer_url' => is_file(storage_path('app/downloads/PILI-Print-Station-Setup.exe')) ? url('/downloads/pili-print-station-setup.exe') : null,
            'server_url' => rtrim((string) config('app.url'), '/'),
        ]);
    }

    /** Creates a print service and returns its token ONCE. Only a hash is stored. */
    public function createAgent(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60', Rule::unique('agents', 'name')]]);

        [$agent, $token] = DB::transaction(function () use ($data, $request) {
            $agent = Agent::create(['name' => $data['name'], 'created_by' => $request->user()->id]);

            return [$agent, $agent->createToken('agent', [Agent::TOKEN_ABILITY])->plainTextToken];
        });
        $this->audit->record('agent.created', $agent, after: ['name' => $agent->name]);

        $code = $agent->newPairingCode();

        return response()->json([
            'agent' => $this->presentAgent($agent->refresh()),
            // The installer only needs the pairing code. The key is for a manual install (docs/PRINT_AGENT.md §2b).
            'pairing_code' => $code,
            'pairing_expires_at' => $agent->pairing_expires_at->toIso8601String(),
            'token' => $token,
            'server_url' => rtrim((string) config('app.url'), '/'),
        ], 201);
    }

    /** A new pairing code for a print station, to install it (again) on a PC. Pairing replaces the station's key. */
    public function pairingCode(Agent $agent): JsonResponse
    {
        abort_if($agent->revoked_at !== null, 422, __('pos.printing.station_removed'));
        $code = $agent->newPairingCode();
        $this->audit->record('agent.pairing_code', $agent, after: ['expires_at' => $agent->pairing_expires_at->toIso8601String()]);

        return response()->json([
            'pairing_code' => $code,
            'pairing_expires_at' => $agent->pairing_expires_at->toIso8601String(),
            'server_url' => rtrim((string) config('app.url'), '/'),
        ]);
    }

    public function revokeAgent(Agent $agent): JsonResponse
    {
        DB::transaction(function () use ($agent) {
            $agent->tokens()->delete();
            $agent->forceFill(['revoked_at' => now()])->save();
        });
        $this->audit->record('agent.revoked', $agent, after: ['revoked' => true]);

        return response()->json($this->presentAgent($agent));
    }

    // ── Health and alerts ──

    public function health(): JsonResponse
    {
        $printers = Printer::query()->with('status')->orderBy('name')->get();
        $counts = PrintJob::query()
            ->select('printer_id', 'status', DB::raw('COUNT(*) AS n'), DB::raw('MIN(created_at) AS oldest'))
            ->whereIn('status', ['queued', 'sending', 'dead'])
            ->groupBy('printer_id', 'status')->get()->groupBy('printer_id');

        $problems = PrintJob::query()
            ->with('printer:id,name,active')
            ->where(fn ($q) => $q->where('status', 'dead')->whereNull('rerouted_to_job_id')
                ->orWhere(fn ($q) => $q->where('status', 'queued')->where('created_at', '<', now()->subSeconds(self::STUCK_SECONDS))))
            ->orderBy('id')->limit(100)->get();

        return response()->json([
            'agents' => Agent::query()->whereNull('revoked_at')->orderBy('name')->get()->map(fn (Agent $a) => $this->presentAgent($a)),
            'printers' => $printers->map(function (Printer $p) use ($counts) {
                $byStatus = ($counts[$p->id] ?? collect())->keyBy('status');

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'active' => $p->active,
                    'state' => $p->status?->isFresh() ? $p->status->state : 'unknown',
                    'detail' => $p->status?->detail,
                    'checked_at' => $p->status?->checked_at?->toIso8601String(),
                    'last_online_at' => $p->status?->last_online_at?->toIso8601String(),
                    'queued' => (int) ($byStatus['queued']->n ?? 0),
                    'sending' => (int) ($byStatus['sending']->n ?? 0),
                    'dead' => (int) ($byStatus['dead']->n ?? 0),
                ];
            }),
            'problems' => $problems->map(fn (PrintJob $j) => $this->presentJob($j)),
        ]);
    }

    /** Small summary polled by the app layout to show a warning banner. */
    public function alerts(): JsonResponse
    {
        $hasPrinters = Printer::query()->where('active', true)->exists();
        $agents = Agent::query()->whereNull('revoked_at')->get();

        return response()->json([
            'dead_jobs' => PrintJob::query()->where('status', 'dead')->whereNull('rerouted_to_job_id')->count(),
            'stuck_jobs' => PrintJob::query()->where('status', 'queued')->where('created_at', '<', now()->subSeconds(self::STUCK_SECONDS))->count(),
            'printers_down' => Printer::query()->where('active', true)->whereHas('status', fn ($q) => $q
                ->whereIn('state', ['offline', 'paper_out'])
                ->where('checked_at', '>', now()->subSeconds(PrinterStatus::FRESH_SECONDS)))->count(),
            'agent_offline' => $hasPrinters && ! $agents->contains(fn (Agent $a) => $a->isOnline()),
        ]);
    }

    // ── Problem jobs ──

    public function retry(Request $request, PrintJob $job): JsonResponse
    {
        $data = $request->validate(['printer_id' => ['sometimes', 'nullable', 'integer', Rule::exists('printers', 'id')]]);
        $target = isset($data['printer_id']) ? Printer::find($data['printer_id']) : null;

        return response()->json($this->presentJob($this->queue->retry($request->user(), $job, $target)->load('printer:id,name,active')));
    }

    public function cancel(Request $request, PrintJob $job): JsonResponse
    {
        return response()->json($this->presentJob($this->queue->cancel($request->user(), $job)->load('printer:id,name,active')));
    }

    /** What the ticket looks like on paper (same layout code as the agent). */
    public function preview(PrintJob $job): JsonResponse
    {
        try {
            $lines = (new TextPreview)->render((new TicketComposer)->compose($job->payload, ['attempt' => max(1, $job->attempts)]));
        } catch (\Throwable $e) {
            $lines = ['('.$e->getMessage().')'];
        }

        return response()->json(['id' => $job->id, 'lines' => $lines]);
    }

    public function testPrint(Request $request, Printer $printer): JsonResponse
    {
        $job = $this->queue->testPrint($request->user(), $printer);

        return response()->json(['print_job_id' => $job->id], 201);
    }

    /** @return array<string, mixed> */
    private function presentAgent(Agent $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'online' => $a->isOnline(),
            'last_seen_at' => $a->last_seen_at?->toIso8601String(),
            'version' => $a->version,
            'hostname' => $a->hostname,
            'outbox_pending' => $a->outbox_pending,
            'revoked' => $a->revoked_at !== null,
            'paired_at' => $a->paired_at?->toIso8601String(),
            'devices' => $a->foundDevices(),
        ];
    }

    /** "Find printers": the print service looks again on its PC at its next heartbeat (within ~15 s). */
    public function findDevices(Agent $agent): JsonResponse
    {
        abort_if($agent->revoked_at !== null, 404);
        $agent->forceFill(['devices_requested_at' => now()])->save();

        return response()->json(['agent' => $this->presentAgent($agent)]);
    }

    /** @return array<string, mixed> */
    private function presentJob(PrintJob $j): array
    {
        return [
            'id' => $j->id,
            'kind' => $j->kind,
            'status' => $j->status,
            'printer' => $j->printer?->only(['id', 'name', 'active']),
            'attempts' => $j->attempts,
            'last_error' => $j->last_error,
            'copy_no' => $j->copy_no,
            'order_id' => $j->order_id,
            'summary' => $j->kind === 'order'
                ? trim(($j->payload['table']['name'] ?? '').' #'.($j->payload['order']['number'] ?? '').' · '.implode(', ', array_column($j->payload['sections'] ?? [], 'department')))
                : ($j->kind === 'test' ? 'Test' : $j->kind),
            'created_at' => $j->created_at?->toIso8601String(),
            'dead_at' => $j->dead_at?->toIso8601String(),
        ];
    }
}
