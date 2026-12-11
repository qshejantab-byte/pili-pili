<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A thermal printer (ESC/POS). Paper widths follow POS_REBUILD_PLAN.md §5.1.
 * It is reached over the network (TCP 9100), over USB or Bluetooth on a print-service PC,
 * or over Bluetooth/USB on a staff phone or tablet (see TRANSPORTS).
 */
#[Fillable(['name', 'transport', 'ip', 'port', 'address', 'baud_rate', 'agent_id', 'paper_mm', 'codepage', 'is_cashier', 'fallback_printer_id', 'active'])]
class Printer extends Model
{
    /** Paper width (mm) => characters per line. */
    public const PAPER_SIZES = [58 => 32, 80 => 48, 112 => 64];

    /** How the printer is reached. */
    public const TRANSPORTS = ['network', 'usb_spooler', 'usb_serial', 'bluetooth_serial', 'web_bluetooth', 'web_usb'];

    /** Printed by a print service (agent) on a venue PC. */
    public const AGENT_TRANSPORTS = ['network', 'usb_spooler', 'usb_serial', 'bluetooth_serial'];

    /** Plugged into or paired with one PC: only that PC's print service can print them. */
    public const LOCAL_TRANSPORTS = ['usb_spooler', 'usb_serial', 'bluetooth_serial'];

    /** Printed from the app by the phone or tablet the printer is connected to. */
    public const DEVICE_TRANSPORTS = ['web_bluetooth', 'web_usb'];

    /** Speeds offered for a COM port (Bluetooth ignores it; a USB virtual COM port may need it). */
    public const BAUD_RATES = [9600, 19200, 38400, 57600, 115200];

    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['port' => 'integer', 'baud_rate' => 'integer', 'agent_id' => 'integer', 'paper_mm' => 'integer', 'is_cashier' => 'boolean', 'active' => 'boolean'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function isDevicePrinter(): bool
    {
        return in_array($this->transport, self::DEVICE_TRANSPORTS, true);
    }

    /** A short human description of where the printer is: "192.168.1.50:9100", "USB: XP-80", "Bluetooth: COM5". */
    public function location(): string
    {
        return match ($this->transport) {
            'usb_spooler', 'usb_serial' => 'USB: '.$this->address,
            'bluetooth_serial' => 'Bluetooth: '.$this->address,
            'web_bluetooth' => 'Bluetooth (phone/tablet)',
            'web_usb' => 'USB (phone/tablet)',
            default => $this->ip.':'.$this->port,
        };
    }

    /** What a print service needs to reach the printer (sent in the heartbeat answer and with each job). */
    public function forAgent(): array
    {
        return $this->only(['id', 'name', 'transport', 'ip', 'port', 'address', 'baud_rate', 'paper_mm', 'codepage', 'active']);
    }

    public function fallback(): BelongsTo
    {
        return $this->belongsTo(self::class, 'fallback_printer_id');
    }

    /** Character tables the agent can encode (see PiliAgent\EscPos\EscPosEncoder). */
    public const CODEPAGES = ['cp858', 'cp850', 'cp437', 'wpc1252'];

    public function status(): HasOne
    {
        return $this->hasOne(PrinterStatus::class);
    }

    /** Turned on, but the agent recently reported it unreachable or out of paper. */
    public function isDown(): bool
    {
        // A phone/tablet printer that no device reported recently (phone off or asleep, app closed) counts as down:
        // new tickets then go to its backup printer, if it has one.
        if ($this->isDevicePrinter() && ! $this->status?->isFresh()) {
            return true;
        }

        return (bool) $this->status?->isDown();
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }
}
