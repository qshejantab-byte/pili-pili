<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Services\Printing\CurrentDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes which registered device sent the request (X-Pili-Device: {id}.{key}). A missing or wrong header is
 * not an error: the request goes on with the venue's default print settings.
 */
class IdentifyDevice
{
    public function __construct(private readonly CurrentDevice $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $device = Device::fromHeader($request->header('X-Pili-Device'));
        $this->current->device = $device;

        if ($device !== null && ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinute()))) {
            $device->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
