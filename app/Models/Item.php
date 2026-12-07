<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A sellable menu item. base_price is an integer amount in the venue currency (RWF has no cents). */
#[Fillable(['category_id', 'department_id', 'name', 'base_price', 'sort_order', 'active'])]
class Item extends Model
{
    public const MAX_PRICE = 100_000_000;

    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['base_price' => 'integer', 'track_stock' => 'boolean', 'sort_order' => 'integer', 'active' => 'boolean'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** The item's own stock line when it is sold as it is and counts its stock (ProductStock). */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    /** The current recipe (phase 8); null = this item uses no stock. Set only by RecipeService. */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }
}
