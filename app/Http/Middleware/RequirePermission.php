<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('permission:users.manage') or 'permission:users.manage|roles.manage' (any of).
 * There is no override path: a denied action is refused and audited.
 */
class RequirePermission
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();
        $keys = explode('|', $permissions);

        foreach ($keys as $key) {
            if ($user?->hasPermission($key)) {
                return $next($request);
            }
        }

        $this->audit->record('access.denied', context: [
            'permission' => $keys,
            'method' => $request->method(),
            'path' => '/'.$request->path(),
        ]);

        return response()->json([
            'message' => __('pos.errors.forbidden'),
            'code' => 'forbidden',
            'permission' => $keys,
        ], Response::HTTP_FORBIDDEN);
    }
}
