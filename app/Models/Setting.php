<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Single-row venue settings (POS_REBUILD_PLAN.md §1, §4). Currency is fixed to RWF. */
#[Fillable([
    'venue_name', 'phone', 'receipt_footer', 'idle_timeout_minutes', 'day_starts_hour', 'default_locale', 'ticket_locale',
    'service_charge_enabled', 'service_charge_percent', 'service_charge_optional', 'tips_enabled', 'agent_lan_url',
])]
class Setting extends Model
{
    public const MIN_IDLE_MINUTES = 1;

    public const MAX_IDLE_MINUTES = 480;

    public const MAX_SERVICE_CHARGE_PERCENT = 30;

    protected $attributes = [
        'phone' => null,
        'logo_path' => null,
        'receipt_footer' => null,
        'currency' => 'RWF',
        'service_charge_enabled' => false,
        'service_charge_percent' => 0,
        'service_charge_optional' => false,
        'tips_enabled' => true,
        'idle_timeout_minutes' => 15,
        'day_starts_hour' => 5,
        'default_locale' => 'en',
        'ticket_locale' => 'en',
    ];

    protected function casts(): array
    {
        return [
            'idle_timeout_minutes' => 'integer',
            'day_starts_hour' => 'integer',
            'service_charge_enabled' => 'boolean',
            'service_charge_percent' => 'float',
            'service_charge_optional' => 'boolean',
            'tips_enabled' => 'boolean',
        ];
    }

    public static function current(): ?self
    {
        return static::query()->first();
    }

    /** Versioned so browsers and devices pick up a new logo immediately. */
    public function logoUrl(): ?string
    {
        return $this->logo_path ? '/api/venue/logo?v='.substr(md5($this->logo_path), 0, 10) : null;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            ...$this->only([
                'venue_name', 'phone', 'receipt_footer', 'currency', 'idle_timeout_minutes', 'day_starts_hour', 'default_locale', 'ticket_locale',
                'service_charge_enabled', 'service_charge_percent', 'service_charge_optional', 'tips_enabled', 'agent_lan_url',
            ]),
            'logo_url' => $this->logoUrl(),
        ];
    }
}
