<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'sort_order', 'active'])]
class Menu extends Model
{
    protected $hidden = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'active' => 'boolean'];
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * Families are no longer grouped in menus (owner decision, 2026-12-07): they all live in one menu that is never
     * shown. Returns it, creating it the first time.
     */
    public static function defaultId(): int
    {
        return static::query()->where('active', true)->orderBy('sort_order')->orderBy('id')->value('id')
            ?? static::create(['name' => 'Menu', 'sort_order' => 1, 'active' => true])->id;
    }
}
