<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Rules\SecurePin;
use App\Services\AuditLogger;
use App\Support\PermissionCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class SetupController extends Controller
{
    public static function needsSetup(): bool
    {
        return ! User::query()->where('is_owner', true)->exists();
    }

    public function status(): JsonResponse
    {
        return response()->json(['needs_setup' => self::needsSetup()]);
    }

    /** First-run only: creates venue settings, the permission catalogue, starter roles and the Owner. */
    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        abort_unless(self::needsSetup(), 409, __('pos.errors.already_setup'));

        $data = $request->validate([
            'venue_name' => ['required', 'string', 'max:120'],
            'owner_name' => ['required', 'string', 'max:80'],
            'username' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9._-]+$/i'],
            'pin' => ['required', 'confirmed', new SecurePin],
            'locale' => ['required', Rule::in(['en', 'fr'])],
        ]);

        try {
            $owner = DB::transaction(function () use ($data) {
                Setting::query()->lockForUpdate()->first() ?? Setting::create([
                    'venue_name' => $data['venue_name'],
                    'default_locale' => $data['locale'],
                ]);

                Permission::syncCatalog();

                foreach (PermissionCatalog::STARTER_ROLES as $name => $keys) {
                    $role = Role::firstOrCreate(['name' => $name]);
                    $role->permissions()->sync(Permission::idsFor($keys));
                }

                $owner = new User([
                    'name' => $data['owner_name'],
                    'username' => strtolower($data['username']),
                    'locale' => $data['locale'],
                ]);
                $owner->pin_hash = Hash::make($data['pin']);
                $owner->is_owner = true;
                $owner->last_login_at = now();
                $owner->save();

                return $owner;
            });
        } catch (UniqueConstraintViolationException) {
            // Another request completed setup first; the owner_guard index refuses a second Owner.
            abort(409, __('pos.errors.already_setup'));
        }

        $audit->record('setup.completed', $owner, after: $owner->toAuditArray(), actor: $owner);

        Auth::guard('web')->login($owner);
        $request->session()->regenerate();
        $audit->record('auth.login', $owner, actor: $owner);

        return response()->json(AuthController::profile($owner), 201);
    }
}
