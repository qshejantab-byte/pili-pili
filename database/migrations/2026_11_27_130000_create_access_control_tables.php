<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 access control: PIN users, roles, permissions, per-user overrides.
 *
 * The Laravel starter `users` table is reshaped for PIN login. Email and
 * password columns are removed because staff authenticate with a username
 * and a 4-6 digit PIN only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('module', 30)->index();
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::dropIfExists('password_reset_tokens');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->dropColumn(['email', 'email_verified_at', 'password', 'remember_token']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 40)->unique()->after('name');
            $table->string('pin_hash')->after('username');
            $table->boolean('is_owner')->default(false)->after('pin_hash');
            $table->foreignId('role_id')->nullable()->after('is_owner')->constrained()->restrictOnDelete();
            $table->boolean('active')->default(true)->after('role_id');
            $table->unsignedTinyInteger('failed_pin_attempts')->default(0)->after('active');
            $table->timestamp('locked_until')->nullable()->after('failed_pin_attempts');
            $table->string('locale', 2)->default('en')->after('locked_until');
            $table->timestamp('last_login_at')->nullable()->after('locale');
            // Generated column + unique index: the database itself guarantees a single Owner.
            $table->boolean('owner_guard')->nullable()->storedAs('IF(is_owner, 1, NULL)')->unique();
        });

        Schema::create('user_permissions', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->enum('effect', ['grant', 'deny']);
            $table->primary(['user_id', 'permission_id']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('venue_name', 120);
            $table->unsignedSmallInteger('idle_timeout_minutes')->default(15);
            $table->string('default_locale', 2)->default('en');
            $table->timestamps();
        });

        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 60)->index();
            $table->string('entity_type', 60)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('context')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('user_permissions');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['owner_guard']);
            $table->dropColumn('owner_guard');
            $table->dropConstrainedForeignId('role_id');
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'pin_hash', 'is_owner', 'active', 'failed_pin_attempts', 'locked_until', 'locale', 'last_login_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
