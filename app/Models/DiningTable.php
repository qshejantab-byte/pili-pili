<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A table on the floor plan. Status is driven by orders (phase 2+), never edited by hand. */
#[Fillable(['name', 'area', 'seats', 'active'])]
class DiningTable extends Model
{
    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['seats' => 'integer', 'active' => 'boolean'];
    }
}
