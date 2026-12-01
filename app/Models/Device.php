<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A POS device (phone, tablet, till) allowed to use the venue agent when the internet is down. The device
 * keeps a random key; only its SHA-256 hash is stored here and sent to the agent.
 */
#[Fillable(['name', 'key_hash', 'registered_by', 'active', 'last_seen_at'])]
#[Hidden(['key_hash'])]
class Device extends Model
{
    protected function casts(): array
    {
        return ['active' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
