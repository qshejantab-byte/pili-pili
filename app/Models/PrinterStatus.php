<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** The latest health probe of a printer, reported by an agent. */
#[Fillable(['printer_id', 'state', 'detail', 'latency_ms', 'agent_id', 'checked_at', 'last_online_at'])]
class PrinterStatus extends Model
{
    /** A report older than this is not trusted to mark a printer down. */
    public const FRESH_SECONDS = 90;

    public $timestamps = false;

    protected $primaryKey = 'printer_id';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'last_online_at' => 'datetime', 'latency_ms' => 'integer'];
    }

    public function isFresh(): bool
    {
        return $this->checked_at !== null && $this->checked_at->gt(now()->subSeconds(self::FRESH_SECONDS));
    }

    public function isDown(): bool
    {
        return $this->isFresh() && in_array($this->state, ['offline', 'paper_out'], true);
    }
}
