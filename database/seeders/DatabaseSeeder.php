<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

/**
 * Only reference data. The Owner, venue and starter roles are created by
 * the first-setup screen, never by a seeder (no default credentials).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Permission::syncCatalog();
    }
}
