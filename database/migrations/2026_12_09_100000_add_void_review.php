<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Void review (owner decision, 2026-12-09). A void still takes effect at once (kitchen, bill, stock); then a
 * second person with "voids.approve" approves or rejects it in the back office. Nobody reviews their own void;
 * the Owner's voids are approved automatically. A rejection puts the item back on the order when it is still open.
 * Voids recorded before this existed are marked approved (nothing to review); the void rows themselves are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_item_voids', function (Blueprint $table) {
            $table->string('review_status', 10)->default('pending')->after('voided_by'); // pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->after('review_status')->constrained('users');
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note', 255)->nullable()->after('reviewed_at');
            $table->foreignId('reinstated_item_id')->nullable()->after('review_note')->constrained('order_items');
            $table->index(['review_status', 'business_date']);
        });
        DB::table('order_item_voids')->update(['review_status' => 'approved', 'review_note' => 'Recorded before void review existed.']);

        Permission::syncCatalog();
        $permission = DB::table('permissions')->where('key', 'voids.approve')->value('id');
        foreach (DB::table('roles')->where('name', 'Manager')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'voids.approve')->delete(); // role links cascade
        Schema::table('order_item_voids', function (Blueprint $table) {
            $table->dropIndex(['review_status', 'business_date']);
            $table->dropConstrainedForeignId('reinstated_item_id');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['review_status', 'reviewed_at', 'review_note']);
        });
    }
};
