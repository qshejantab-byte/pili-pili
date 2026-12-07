<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Front office / back office (owner decision, 2026-12-07): the "backoffice.access" permission decides who may
 * switch to the back office. The Owner has every permission; existing roles named "Manager" (the starter role)
 * receive it once here, as the starter role does at a new set-up. The Owner can change this in Roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Permission::syncCatalog();
        $permission = DB::table('permissions')->where('key', 'backoffice.access')->value('id');
        foreach (DB::table('roles')->where('name', 'Manager')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'backoffice.access')->delete(); // role links cascade
    }
};
