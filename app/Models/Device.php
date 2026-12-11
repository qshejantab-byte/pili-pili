<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A POS device (phone, tablet, till). It registers itself when staff sign in and keeps a random key; only its
 * SHA-256 hash is stored here. The key lets the device use the print station when the internet is down, and
 * tells the cloud which device a request comes from, so its own print settings apply.
 *
 * Print settings: print_mode 'cloud' (the device only talks to the cloud: cloud printing) or 'station' (the device
 * is the PC of print station agent_id). receipt_printer_id: where its bills and receipts print (empty: venue default).
 */
#[Fillable(['name', 'key_hash', 'registered_by', 'active', 'last_seen_at', 'print_mode', 'agent_id', 'receipt_printer_id'])]
#[Hidden(['key_hash'])]
class Device extends Model
{
    public const MODE_CLOUD = 'cloud';

    public const MODE_STATION = 'station';

    public const MODES = [self::MODE_CLOUD, self::MODE_STATION];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'last_seen_at' => 'datetime', 'agent_id' => 'integer', 'receipt_printer_id' => 'integer'];
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    /** The print station this device is (print_mode 'station'). */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function receiptPrinter(): BelongsTo
    {
        return $this->belongsTo(Printer::class, 'receipt_printer_id');
    }

    /** The active device named by an "X-Pili-Device: {id}.{key}" header, or null if the header is missing or wrong. */
    public static function fromHeader(?string $header): ?self
    {
        if ($header === null || ! preg_match('/^(\d{1,10})\.([A-Za-z0-9]{20,100})$/', $header, $m)) {
            return null;
        }
        $device = self::query()->whereKey((int) $m[1])->where('active', true)->first();

        return $device !== null && hash_equals($device->key_hash, hash('sha256', $m[2])) ? $device : null;
    }

    /** What the device and the Devices list show about its print settings. */
    public function printSettings(): array
    {
        $this->loadMissing(['agent', 'receiptPrinter']);

        return [
            'print_mode' => $this->print_mode,
            'station' => $this->agent ? ['id' => $this->agent->id, 'name' => $this->agent->name, 'online' => $this->agent->isOnline(), 'revoked' => $this->agent->revoked_at !== null] : null,
            'receipt_printer' => $this->receiptPrinter ? ['id' => $this->receiptPrinter->id, 'name' => $this->receiptPrinter->name, 'active' => $this->receiptPrinter->active] : null,
        ];
    }
}
