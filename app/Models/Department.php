<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Where an item is prepared (Kitchen, Bar, Pastry…). Its tickets go to one printer. */
#[Fillable(['name', 'printer_id', 'sort_order', 'active'])]
class Department extends Model
{
    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'active' => 'boolean'];
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }
}
