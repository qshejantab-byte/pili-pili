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

    protected $hidden = ['created_at', 'updated_at', 'pairing_code_hash'];

    /** How long a pairing code works. */
    public const PAIRING_MINUTES = 30;

    /** Letters and digits that cannot be mistaken for one another (no 0/O, 1/I/L). */
    private const PAIRING_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime', 'outbox_pending' => 'integer', 'offline_pending' => 'integer', 'offline_failed' => 'integer',
            'offline_oldest_date' => 'date:Y-m-d', 'last_sync_at' => 'datetime',
            'devices' => 'array', 'devices_found_at' => 'datetime', 'devices_requested_at' => 'datetime',
            'pairing_expires_at' => 'datetime', 'paired_at' => 'datetime'];
    }

    /**
     * Printers this print service found on its PC, for the printer form. Empty until it reported (agent 1.7.0+, Windows).
     *
     * @return array{printers: list<array<string, mixed>>, ports: list<array<string, mixed>>, found_at: ?string, looking: bool}
     */
    public function foundDevices(): array
    {
        return [
            'printers' => $this->devices['printers'] ?? [],
            'ports' => $this->devices['ports'] ?? [],
            'found_at' => $this->devices_found_at?->toIso8601String(),
            // An older print service (or one not on Windows) never answers: stop showing "looking" after a minute.
            'looking' => $this->devices_requested_at !== null && $this->devices_requested_at->gt(now()->subMinute()),
        ];
    }

    public function isOnline(): bool
    {
        return $this->revoked_at === null && $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }

    /**
     * A new pairing code (shown once, as ABCD-EFGH), valid PAIRING_MINUTES. It replaces any earlier code.
     * The installer trades it for this station's key with POST /api/pair.
     */
    public function newPairingCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::PAIRING_ALPHABET[random_int(0, strlen(self::PAIRING_ALPHABET) - 1)];
            }
        } while (self::query()->where('pairing_code_hash', hash('sha256', $code))->exists());

        $this->forceFill(['pairing_code_hash' => hash('sha256', $code), 'pairing_expires_at' => now()->addMinutes(self::PAIRING_MINUTES)])->save();

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /** The station a typed pairing code belongs to, if the code is still valid (spaces, dashes and case are ignored). */
    public static function findByPairingCode(string $typed): ?self
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $typed));
        if (strlen($code) !== 8) {
            return null;
        }

        return self::query()->where('pairing_code_hash', hash('sha256', $code))
            ->where('pairing_expires_at', '>', now())->whereNull('revoked_at')->first();
    }
}
