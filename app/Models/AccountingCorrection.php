<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A documented correction shown next to historical figures that are kept as recorded (never rewritten). */
class AccountingCorrection extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'business_date' => 'date:Y-m-d'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Accounting corrections are permanent.'));
        static::deleting(fn () => throw new LogicException('Accounting corrections are permanent.'));
    }
}
