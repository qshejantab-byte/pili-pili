<?php

namespace App\Http\Middleware;

use App\Models\Agent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only a print service with a valid, unrevoked agent token may use the /api/agent routes. */
class EnsureAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $agent = $request->user();

        if (! $agent instanceof Agent || $agent->revoked_at !== null || ! $agent->tokenCan(Agent::TOKEN_ABILITY)) {
            return response()->json(['message' => 'Not a print service.', 'code' => 'not_an_agent'], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
