<?php

namespace App\Services\Printing;

use App\Exceptions\PosConflict;
use App\Models\Agent;
use App\Models\Printer;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The cloud side of printing (POS_REBUILD_PLAN.md §5 step 4).
 *
 * - Each printer is its own queue, printed in order (oldest first). At most one job per printer is
 *   handed out at a time, so a broken printer only holds up its own tickets.
 * - A job is leased for 30 s with a random token; the agent answers with that token.
 * - Each hand-out is one attempt. Failures wait 5, 15, 30, 60 s; after 5 attempts the job is dead,
 *   an alert shows in the app, and an order ticket is re-sent to the printer's backup if it has a working one.
 * - Nothing is discarded silently: dead jobs stay until someone retries, moves or cancels them (audited).
 */
final class PrintQueue
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Jobs for the printers this print service can reach: every network printer not tied to another
     * print service, and the USB/Bluetooth printers plugged into its own PC. Phone/tablet printers are never leased here.
     *
     * @return EloquentCollection<int, PrintJob>
     */
    public function lease(Agent $agent, int $max): EloquentCollection
    {
        $leased = new EloquentCollection;

        foreach (self::printersFor($agent)->pluck('id') as $printerId) {
            if ($leased->count() >= $max) {
                break;
            }
            if ($job = $this->leaseHead($printerId, ['leased_by' => $agent->id, 'leased_by_user' => null])) {
                $leased->push($job);
            }
        }

        return $leased;
    }

    /** @return Builder<Printer> the active printers a print service prints, oldest first */
    public static function printersFor(Agent $agent): Builder
    {
        return Printer::query()
            ->where('active', true)
            ->whereIn('transport', Printer::AGENT_TRANSPORTS)
            ->where(fn ($q) => $q->where('agent_id', $agent->id)->orWhere(fn ($q) => $q->whereNull('agent_id')->where('transport', 'network')))
            ->orderBy('id');
    }

    /** The next ticket of a printer connected to a staff phone or tablet, held by that user's device. */
    public function leaseForDevice(User $user, Printer $printer): ?PrintJob
    {
        if (! $printer->active || ! $printer->isDevicePrinter()) {
            return null;
        }

        return $this->leaseHead($printer->id, ['leased_by' => null, 'leased_by_user' => $user->id]);
    }

    /**
     * Hands out the oldest waiting job of one printer, if it is due. Each printer prints in order, one job at a time.
     *
     * @param  array{leased_by: ?int, leased_by_user: ?int}  $holder
     */
    private function leaseHead(int $printerId, array $holder): ?PrintJob
    {
        $now = now();

        return DB::transaction(function () use ($printerId, $holder, $now) {
            $head = PrintJob::query()
                ->where('printer_id', $printerId)
                ->whereIn('status', ['queued', 'sending'])
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($head === null
                || ($head->status === 'sending' && $head->lease_until?->gt($now))
                || ($head->status === 'queued' && $head->available_at?->gt($now))) {
                return null; // empty, already printing, or waiting before a retry
            }

            if ($head->attempts >= PrintJob::MAX_ATTEMPTS) {
                $this->markDead($head, $head->status === 'sending'
                    ? 'no answer from the print service (it may have stopped)'
                    : ($head->last_error ?? 'too many failed attempts'));

                return null;
            }

            $head->forceFill([
                'status' => 'sending',
                'attempts' => $head->attempts + 1,
                'lease_token' => (string) Str::uuid(),
                'lease_until' => $now->copy()->addSeconds(PrintJob::LEASE_SECONDS),
                ...$holder,
                'available_at' => null,
            ])->save();

            return $head;
        });
    }

    /** What a phone or tablet reports about the printer connected to it. */
    public function deviceReport(Printer $printer, string $state, ?string $detail): void
    {
        $status = PrinterStatus::firstOrNew(['printer_id' => $printer->id]);
        $wasState = $status->exists ? $status->state : null;
        $status->forceFill([
            'state' => $state,
            'detail' => $detail !== null ? Str::limit($detail, 250, '') : null,
            'latency_ms' => null,
            'agent_id' => null,
            'checked_at' => now(),
            'last_online_at' => $state === 'online' ? now() : $status->last_online_at,
        ])->save();

        if ($wasState !== null && $wasState !== $state) {
            $this->audit->record('printer.state_changed', $printer, ['state' => $wasState], ['state' => $state]);
        }
    }

    /**
     * The agent's answer for one job.
     *
     * @param  array{lease_token: string, result: string, error?: ?string, retryable?: bool}  $answer
     */
    public function acknowledge(PrintJob $job, array $answer): PrintJob
    {
        return DB::transaction(function () use ($job, $answer) {
            $job = PrintJob::query()->lockForUpdate()->findOrFail($job->id);

            if ($job->status === 'printed') {
                return $job; // the same answer twice (lost response): already recorded
            }
            if ($job->lease_token === null || ! hash_equals($job->lease_token, $answer['lease_token'])) {
                throw PosConflict::because('lease_lost');
            }

            if ($answer['result'] === 'printed') {
                $late = $job->status === 'dead';
                $job->forceFill([
                    'status' => 'printed', 'printed_at' => now(), 'lease_until' => null, 'last_error' => null,
                ])->save();
                if ($late) {
                    // Declared dead (and maybe re-sent to the backup), then the agent confirmed it after all.
                    $this->audit->record('print_job.printed_late', $job, context: [
                        'rerouted_to_job_id' => $job->rerouted_to_job_id,
                        'note' => 'printed after being declared dead; a duplicate ticket is possible',
                    ]);
                }

                return $job;
            }

            if ($job->status !== 'sending') {
                throw PosConflict::because('lease_lost');
            }

            $error = Str::limit((string) ($answer['error'] ?? 'unknown error'), 250, '');
            if (! ($answer['retryable'] ?? true) || $job->attempts >= PrintJob::MAX_ATTEMPTS) {
                $this->markDead($job, $error);

                return $job;
            }

            $wait = PrintJob::BACKOFF[min($job->attempts, count(PrintJob::BACKOFF)) - 1];
            $job->forceFill([
                'status' => 'queued', 'last_error' => $error, 'lease_until' => null,
                'available_at' => now()->addSeconds($wait),
            ])->save();

            return $job;
        });
    }

    /** Must run inside a transaction holding the job's row lock. */
    private function markDead(PrintJob $job, string $reason): void
    {
        // The lease token is kept so a late "printed" answer can still be recognised.
        $job->forceFill(['status' => 'dead', 'dead_at' => now(), 'lease_until' => null, 'last_error' => Str::limit($reason, 250, '')])->save();
        $this->audit->record('print_job.dead', $job, context: ['printer_id' => $job->printer_id, 'attempts' => $job->attempts, 'error' => $job->last_error]);

        $printer = Printer::with(['fallback.status'])->find($job->printer_id);
        $fallback = $printer?->fallback;
        if ($job->kind === 'order' && $fallback?->active && ! $fallback->isDown()) {
            $copy = $this->copyTo($job, $fallback, null);
            if ($copy) {
                $this->audit->record('print_job.rerouted', $job, context: ['to_job_id' => $copy->id, 'to_printer' => $fallback->name, 'automatic' => true]);
            }
        }
    }

    /** Creates the same ticket on another printer and links it. Returns null if that printer already has it. */
    private function copyTo(PrintJob $job, Printer $printer, ?User $actor): ?PrintJob
    {
        // At most one copy of a given job per printer (enforced by a unique index too).
        if (PrintJob::query()->where('origin_job_id', $job->id)->where('printer_id', $printer->id)->exists()) {
            return null;
        }

        $copy = PrintJob::create([
            'printer_id' => $printer->id,
            'kind' => $job->kind,
            'order_id' => $job->order_id,
            'send_batch_id' => $job->send_batch_id,
            'order_item_id' => $job->order_item_id,
            'copy_no' => $job->copy_no,
            'payload' => $job->payload,
            'status' => 'queued',
            'origin_job_id' => $job->id,
            'created_by' => $actor?->id ?? $job->created_by,
        ]);
        $job->forceFill(['rerouted_to_job_id' => $copy->id])->save();

        return $copy;
    }

    /** Puts a dead or stuck job back in the queue, on the same printer or another one. */
    public function retry(User $actor, PrintJob $job, ?Printer $target): PrintJob
    {
        return DB::transaction(function () use ($actor, $job, $target) {
            $job = PrintJob::query()->lockForUpdate()->findOrFail($job->id);
            if (! in_array($job->status, ['dead', 'queued'], true)) {
                throw PosConflict::because('job_not_retryable');
            }

            if ($target === null || $target->id === $job->printer_id) {
                $before = $job->only(['status', 'attempts', 'last_error']);
                $job->forceFill([
                    'status' => 'queued', 'attempts' => 0, 'available_at' => null, 'lease_until' => null,
                    'lease_token' => null, 'dead_at' => null,
                ])->save();
                $this->audit->record('print_job.retried', $job, $before, $job->only(['status', 'attempts']));

                return $job;
            }

            if (! $target->active) {
                throw ValidationException::withMessages(['printer_id' => __('pos.printing.printer_off')]);
            }
            $copy = $this->copyTo($job, $target, $actor) ?? throw PosConflict::because('already_on_printer');
            $job->forceFill(['status' => 'cancelled', 'lease_until' => null])->save();
            $this->audit->record('print_job.rerouted', $job, context: ['to_job_id' => $copy->id, 'to_printer' => $target->name, 'automatic' => false]);

            return $copy;
        });
    }

    public function cancel(User $actor, PrintJob $job): PrintJob
    {
        return DB::transaction(function () use ($job) {
            $job = PrintJob::query()->lockForUpdate()->findOrFail($job->id);
            if (! in_array($job->status, ['dead', 'queued'], true)) {
                throw PosConflict::because('job_not_retryable');
            }
            $before = $job->status;
            $job->forceFill(['status' => 'cancelled', 'lease_until' => null])->save();
            $this->audit->record('print_job.cancelled', $job, ['status' => $before], ['status' => 'cancelled']);

            return $job;
        });
    }

    public function testPrint(User $actor, Printer $printer): PrintJob
    {
        if (! $printer->active) {
            throw ValidationException::withMessages(['printer' => __('pos.printing.printer_off')]);
        }
        $settings = Setting::current();

        $job = PrintJob::create([
            'printer_id' => $printer->id,
            'kind' => 'test',
            'payload' => [
                'type' => 'test',
                'printer' => $printer->name,
                'ip' => $printer->ip,
                'port' => $printer->port,
                'location' => $printer->location(),
                'paper_mm' => $printer->paper_mm,
                'chars_per_line' => Printer::PAPER_SIZES[$printer->paper_mm] ?? 48,
                'codepage' => $printer->codepage,
                'locale' => $settings?->ticket_locale ?? 'en',
                'venue' => $settings?->venue_name,
                'requested_by' => $actor->name,
                'requested_at' => now()->toIso8601String(),
            ],
            'status' => 'queued',
            'created_by' => $actor->id,
        ]);
        $this->audit->record('printer.test_print', $printer, context: ['print_job_id' => $job->id]);

        return $job;
    }

    /**
     * Stores the agent's heartbeat and printer probes.
     *
     * @param  array{version?: ?string, hostname?: ?string, outbox_pending?: int, printers?: list<array{printer_id: int, state: string, detail?: ?string, latency_ms?: ?int}>}  $report
     */
    public function heartbeat(Agent $agent, array $report, ?string $ip): void
    {
        $agent->forceFill([
            'last_seen_at' => now(),
            'version' => $report['version'] ?? null,
            'hostname' => isset($report['hostname']) ? Str::limit((string) $report['hostname'], 120, '') : null,
            'ip' => $ip,
            'outbox_pending' => (int) ($report['outbox_pending'] ?? 0),
            // Phase 7: offline operations still to replay (they hold the shift and day close).
            'offline_pending' => (int) ($report['offline_pending'] ?? $agent->offline_pending ?? 0),
            'offline_failed' => (int) ($report['offline_failed'] ?? $agent->offline_failed ?? 0),
            'offline_oldest_date' => $report['offline_oldest_date'] ?? null,
        ])->save();

        if (isset($report['devices'])) {
            $devices = [
                'printers' => array_values(array_map(fn ($p) => array_intersect_key($p, array_flip(['name', 'driver', 'port', 'via', 'status'])), $report['devices']['printers'] ?? [])),
                'ports' => array_values(array_map(fn ($p) => ['port' => strtoupper($p['port'])] + array_intersect_key($p, array_flip(['via', 'name', 'address'])), $report['devices']['ports'] ?? [])),
            ];
            $agent->forceFill([
                'devices' => $devices,
                'devices_found_at' => now(),
                // The answer to "Find printers" ends the wait.
                'devices_requested_at' => ! empty($report['devices']['answer']) ? null : $agent->devices_requested_at,
            ])->save();
        }

        $known = Printer::query()->pluck('id')->flip();
        foreach ($report['printers'] ?? [] as $probe) {
            if (! $known->has($probe['printer_id'])) {
                continue;
            }
            $status = PrinterStatus::firstOrNew(['printer_id' => $probe['printer_id']]);
            $wasState = $status->exists ? $status->state : null;
            $status->forceFill([
                'state' => $probe['state'],
                'detail' => isset($probe['detail']) ? Str::limit((string) $probe['detail'], 250, '') : null,
                'latency_ms' => $probe['latency_ms'] ?? null,
                'agent_id' => $agent->id,
                'checked_at' => now(),
                'last_online_at' => $probe['state'] === 'online' ? now() : $status->last_online_at,
            ])->save();

            if ($wasState !== null && $wasState !== $probe['state']) {
                $this->audit->record('printer.state_changed', Printer::find($probe['printer_id']), ['state' => $wasState], ['state' => $probe['state']]);
            }
        }
    }
}
