<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ingredient of a recipe version: quantity (base unit) used by ONE unit of the menu item. */
class RecipeLine extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }
}
