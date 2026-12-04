<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Phase 9: the reports.payments permission (payment methods, refunds and reversals, electronic reconciliation). */
return new class extends Migration
{
    public function up(): void
    {
        Permission::syncCatalog();
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'reports.payments')->delete();
    }
};
