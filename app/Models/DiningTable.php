<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A table on the floor plan. Status is driven by orders, never edited by hand. */
#[Fillable(['name', 'area', 'seats', 'active'])]
class DiningTable extends Model
{
    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['seats' => 'integer', 'active' => 'boolean'];
    }

    public function currentAssignment(): HasOne
    {
        return $this->hasOne(TableAssignment::class)->whereNull('ended_at');
    }

    public function activeOrder(): HasOne
    {
        return $this->hasOne(Order::class)->whereIn('status', Order::ACTIVE_STATUSES);
    }
}
