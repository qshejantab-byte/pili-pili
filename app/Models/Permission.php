<?php

namespace App\Models;

use App\Support\PermissionCatalog;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['key', 'module'])]
class Permission extends Model
{
    /** Insert any catalogue keys missing from the database. Idempotent. */
    public static function syncCatalog(): void
    {
        foreach (PermissionCatalog::all() as $key) {
            static::firstOrCreate(['key' => $key], ['module' => PermissionCatalog::moduleOf($key)]);
        }
    }

    /**
     * @param  list<string>  $keys
     * @return list<int>
     */
    public static function idsFor(array $keys): array
    {
        return static::whereIn('key', $keys)->pluck('id')->all();
    }
}
