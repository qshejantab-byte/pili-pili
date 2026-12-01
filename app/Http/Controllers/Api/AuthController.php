<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceSessionPolicy;
use App\Models\Setting;
use App\Models\User;
use App\Rules\SecurePin;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** @return array<string, mixed> */
    public static function profile(User $user): array
    {
        $settings = Setting::current();
        $user->loadMissing('role');

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'locale' => $user->locale,
                'is_owner' => $user->is_owner,
                'role' => $user->role?->only(['id', 'name']),
            ],
            'permissions' => $user->effectivePermissions(),
            'settings' => [
                'venue_name' => $settings?->venue_name,
                'idle_timeout_minutes' => $settings?->idle_timeout_minutes,
                'currency' => $settings?->currency ?? 'RWF',
                'logo_url' => $settings?->logoUrl(),
                'agent_lan_url' => $settings?->agent_lan_url,
            ],
        ];
    }

    public function login(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:40'],
            'pin' => ['required', 'string', 'max:6'],
        ]);
        $username = strtolower($data['username']);

        $result = DB::transaction(function () use ($username, $data) {
            /** @var User|null $user */
            $user = User::query()->where('username', $username)->lockForUpdate()->first();

            if ($user === null) {
                Hash::check($data['pin'], '$2y$12$'.str_repeat('a', 53)); // equalise timing

                return ['ok' => false, 'reason' => 'unknown_user', 'user' => null];
            }

            if ($user->isLocked()) {
                return ['ok' => false, 'reason' => 'locked', 'user' => $user];
            }

            if (! Hash::check($data['pin'], $user->pin_hash)) {
                $user->failed_pin_attempts++;
                $locked = $user->failed_pin_attempts >= User::MAX_PIN_ATTEMPTS;

                if ($locked) {
                    $user->locked_until = now()->addMinutes(User::LOCKOUT_MINUTES);
                    $user->failed_pin_attempts = 0;
                }
                $user->save();

                return ['ok' => false, 'reason' => $locked ? 'now_locked' : 'wrong_pin', 'user' => $user];
            }

            if (! $user->active) {
                return ['ok' => false, 'reason' => 'inactive', 'user' => $user];
            }

            $user->failed_pin_attempts = 0;
            $user->locked_until = null;
            $user->last_login_at = now();
            $user->save();

            return ['ok' => true, 'reason' => null, 'user' => $user];
        });

        /** @var User|null $user */
        $user = $result['user'];

        if (! $result['ok']) {
            $audit->record(
                $result['reason'] === 'now_locked' ? 'auth.locked' : 'auth.login_failed',
                $user,
                context: ['reason' => $result['reason'], 'username' => $username],
                actor: $user,
            );

            if (in_array($result['reason'], ['locked', 'now_locked'], true)) {
                return response()->json([
                    'message' => __('pos.auth.locked', ['minutes' => (int) ceil(now()->diffInMinutes($user->locked_until))]),
                    'code' => 'locked',
                ], 423);
            }

            // Same message for unknown user, wrong PIN and inactive account: no account enumeration.
            throw ValidationException::withMessages(['pin' => __('pos.auth.failed')]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(EnforceSessionPolicy::SESSION_KEY, now()->getTimestamp());
        $audit->record('auth.login', $user, actor: $user);

        return response()->json(self::profile($user));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(self::profile($request->user()));
    }

    public function logout(Request $request, AuditLogger $audit): JsonResponse
    {
        $audit->record('auth.logout', $request->user());
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(status: 204);
    }

    public function changePin(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'current_pin' => ['required', 'string'],
            'pin' => ['required', 'confirmed', 'different:current_pin', new SecurePin],
        ]);
        $user = $request->user();

        if (! Hash::check($data['current_pin'], $user->pin_hash)) {
            throw ValidationException::withMessages(['current_pin' => __('pos.auth.wrong_current_pin')]);
        }

        $user->pin_hash = Hash::make($data['pin']);
        $user->save();
        // End every other session of this user (sessions use the database driver).
        DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();
        $audit->record('auth.pin_changed', $user);

        return response()->json(status: 204);
    }

    public function updateLocale(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(['en', 'fr'])]]);
        $user = $request->user();
        $before = $user->locale;
        $user->update(['locale' => $data['locale']]);
        $audit->record('user.locale_changed', $user, ['locale' => $before], ['locale' => $user->locale]);

        return response()->json(self::profile($user));
    }
}
