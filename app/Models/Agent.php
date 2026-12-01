<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Sanctum\HasApiTokens;

/**
 * A venue print service (Local Agent). It signs in with a bearer token created once by a manager,
 * and can only use the /api/agent routes.
 */
#[Fillable(['name', 'created_by'])]
class Agent extends Model
{
    use HasApiTokens;

    public const ONLINE_SECONDS = 60;

    public const TOKEN_ABILITY = 'agent:print';

    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime', 'outbox_pending' => 'integer', 'offline_pending' => 'integer', 'offline_failed' => 'integer',
            'offline_oldest_date' => 'date:Y-m-d', 'last_sync_at' => 'datetime'];
    }

    public function isOnline(): bool
    {
        return $this->revoked_at === null && $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }
}
