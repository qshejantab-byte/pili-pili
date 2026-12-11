<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PosConflict;
use App\Http\Controllers\Controller;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Services\Printing\PrintQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PiliAgent\EscPos\EscPosEncoder;
use PiliAgent\EscPos\TicketComposer;
use Throwable;

/**
 * Printers connected to a staff phone or tablet (Bluetooth or USB), printed from the app (permission printers.device).
 *
 * The device asks for the printer's next ticket, receives it as ready-made ESC/POS bytes (the same layout code as the
 * venue print service), writes them to the printer and answers with the lease token. The cloud queue, retries, dead
 * tickets and backup printer work exactly as for the print service.
 */
class DevicePrintController extends Controller
{
    public function __construct(private readonly PrintQueue $queue) {}

    public function index(): JsonResponse
    {
        $printers = Printer::query()->where('active', true)->whereIn('transport', Printer::DEVICE_TRANSPORTS)->with('status')->orderBy('name')->get();

        return response()->json(['data' => $printers->map(fn (Printer $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'transport' => $p->transport,
            'paper_mm' => $p->paper_mm,
            'state' => $p->status?->isFresh() ? $p->status->state : 'unknown',
            'waiting' => PrintJob::query()->where('printer_id', $p->id)->whereIn('status', ['queued', 'sending'])->count(),
        ])->values()]);
    }

    /** Reports the printer's state as the device sees it and, when it is connected, hands out its next ticket. */
    public function lease(Request $request, Printer $printer): JsonResponse
    {
        $this->assertDevicePrinter($printer);
        $data = $request->validate([
            'state' => ['required', Rule::in(['online', 'offline', 'paper_out'])],
            'detail' => ['nullable', 'string', 'max:250'],
        ]);
        $this->queue->deviceReport($printer, $data['state'], $data['detail'] ?? null);

        $job = $data['state'] === 'online' ? $this->queue->leaseForDevice($request->user(), $printer) : null;
        if ($job === null) {
            return response()->json(['job' => null]);
        }

        try {
            $origin = $job->origin_job_id ? PrintJob::with('printer:id,name')->find($job->origin_job_id) : null;
            $layout = (new TicketComposer)->compose($job->payload, ['attempt' => $job->attempts, 'rerouted_from' => $origin?->printer?->name]);
            $bytes = (new EscPosEncoder)->encode($layout, (string) $printer->codepage);
        } catch (Throwable $e) {
            // A ticket that cannot be laid out will never print: record it as failed for good (an alert shows).
            $this->queue->acknowledge($job, ['lease_token' => $job->lease_token, 'result' => 'failed', 'error' => 'cannot print: '.$e->getMessage(), 'retryable' => false]);

            return response()->json(['job' => null]);
        }

        return response()->json(['job' => [
            'id' => $job->id,
            'kind' => $job->kind,
            'lease_token' => $job->lease_token,
            'lease_until' => $job->lease_until->toIso8601String(),
            'attempt' => $job->attempts,
            'bytes' => base64_encode($bytes),
        ]]);
    }

    public function ack(Request $request, Printer $printer, PrintJob $job): JsonResponse
    {
        $this->assertDevicePrinter($printer);
        if ($job->printer_id !== $printer->id) {
            abort(404);
        }
        if ((int) $job->leased_by_user !== $request->user()->id && $job->status !== 'printed') {
            throw PosConflict::because('lease_lost');
        }
        $answer = $request->validate([
            'lease_token' => ['required', 'uuid'],
            'result' => ['required', Rule::in(['printed', 'failed'])],
            'error' => ['nullable', 'string', 'max:500'],
            'retryable' => ['sometimes', 'boolean'],
        ]);
        $job = $this->queue->acknowledge($job, $answer);

        return response()->json(['id' => $job->id, 'status' => $job->status]);
    }

    private function assertDevicePrinter(Printer $printer): void
    {
        if (! $printer->isDevicePrinter() || ! $printer->active) {
            abort(404);
        }
    }
}
