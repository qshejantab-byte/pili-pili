<?php

namespace App\Models;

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
    'lease_until', 'last_error', 'printed_at', 'created_by',
])]
class PrintJob extends Model
{
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'copy_no' => 'integer',
            'attempts' => 'integer',
            'lease_until' => 'datetime',
            'printed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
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
