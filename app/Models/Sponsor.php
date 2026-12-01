<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A company that pays the difference on sponsored prices (POS_REBUILD_PLAN.md §5 step 9 "what each sponsor owes"). */
#[Fillable(['name', 'contact', 'active'])]
class Sponsor extends Model
{
    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
