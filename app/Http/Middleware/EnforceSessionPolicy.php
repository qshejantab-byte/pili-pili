<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session when the user is idle longer than the Owner's setting,
 * or when the account has been deactivated or locked since login.
 */
class EnforceSessionPolicy
{
    public const SESSION_KEY = 'pos.last_activity_at';

    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        // Staff routes are for staff sessions only. A print-service token is refused here.
        if (! $user instanceof User) {
            return response()->json(['message' => __('pos.errors.session_ended'), 'code' => 'not_a_user'], Response::HTTP_UNAUTHORIZED);
        }

        $reason = null;
        $timeout = (Setting::current()?->idle_timeout_minutes ?? 15) * 60;
        $last = (int) $request->session()->get(self::SESSION_KEY, now()->getTimestamp());

        if (! $user->active) {
            $reason = 'inactive';
        } elseif ($user->isLocked()) {
            $reason = 'locked';
        } elseif (now()->getTimestamp() - $last > $timeout) {
            $reason = 'idle';
        }

        if ($reason !== null) {
            $this->audit->record('auth.session_ended', $user, context: ['reason' => $reason], actor: $user);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => __('pos.errors.session_ended'),
                'code' => 'session_ended',
                'reason' => $reason,
            ], Response::HTTP_UNAUTHORIZED);
        }

        $request->session()->put(self::SESSION_KEY, now()->getTimestamp());

        return $next($request);
    }
}
