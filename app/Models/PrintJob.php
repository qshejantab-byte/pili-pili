<?php

namespace App\Models;

use App\Support\ReplayContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A ticket waiting for (or done by) the Local Agent (phase 3). The payload holds everything needed
 * to print without reading the database again, and never changes after creation.
 */
#[Fillable([
    'printer_id', 'kind', 'order_id', 'send_batch_id', 'copy_no', 'payload', 'status', 'attempts',
    'available_at', 'lease_until', 'lease_token', 'leased_by', 'last_error', 'printed_at', 'dead_at',
    'rerouted_to_job_id', 'origin_job_id', 'bill_id', 'receipt_id', 'created_by', 'request_uuid', 'order_item_id',
])]
class PrintJob extends Model
{
    /** Attempts before a job is declared dead (POS_REBUILD_PLAN.md §5 step 4). */
    public const MAX_ATTEMPTS = 5;

    /** Seconds the agent may hold a job before it is handed out again. */
    public const LEASE_SECONDS = 30;

    /** Wait before retry n (1-based), in seconds. */
    public const BACKOFF = [5, 15, 30, 60];

    protected $hidden = ['lease_token', 'send_guard'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'copy_no' => 'integer',
            'attempts' => 'integer',
            'lease_until' => 'datetime',
            'printed_at' => 'datetime',
            'available_at' => 'datetime',
            'dead_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Replaying an offline operation: what the venue agent already printed is recorded as printed, not queued again.
        static::creating(function (self $job) {
            if (ReplayContext::printedOffline((int) $job->printer_id)) {
                $job->status = 'printed';
                $job->printed_at = now();
                $job->attempts = max(1, (int) $job->attempts);
            }
        });
        static::updating(function (self $job) {
            if ($job->isDirty('payload') || $job->isDirty('printer_id') || $job->isDirty('copy_no')) {
                throw new LogicException('A print job\'s content and printer never change; create a new job instead.');
            }
        });
        static::deleting(fn () => throw new LogicException('Print jobs are never deleted.'));
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }
}
