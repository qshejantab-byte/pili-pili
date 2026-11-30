<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Single-row venue settings. Phase 1 adds logo, phone, footer, service charge, etc. */
#[Fillable(['venue_name', 'idle_timeout_minutes', 'default_locale'])]
class Setting extends Model
{
    public const MIN_IDLE_MINUTES = 1;

    public const MAX_IDLE_MINUTES = 480;

    protected $attributes = [
        'idle_timeout_minutes' => 15,
        'default_locale' => 'en',
    ];

    protected function casts(): array
    {
        return ['idle_timeout_minutes' => 'integer'];
    }

    public static function current(): ?self
    {
        return static::query()->first();
    }
}
