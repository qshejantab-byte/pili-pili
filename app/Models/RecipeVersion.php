<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One saved version of a menu item's recipe. Never edited: saving a recipe makes the next version, so stock
 * movements that point at an older version still show exactly what was deducted and why.
 */
class RecipeVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function lines(): HasMany
    {
        return $this->hasMany(RecipeLine::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
