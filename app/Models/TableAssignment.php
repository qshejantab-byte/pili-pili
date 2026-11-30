<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who serves a table. The current assignment has no ended_at; history is kept, never edited. */
#[Fillable(['dining_table_id', 'user_id', 'assigned_by', 'started_at', 'ended_at', 'ended_by'])]
class TableAssignment extends Model
{
    public $timestamps = false;

    protected $hidden = ['current_guard'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }
}
