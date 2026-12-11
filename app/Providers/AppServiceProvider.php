<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per request (and per queued job): the device the request comes from, see IdentifyDevice.
        $this->app->scoped(\App\Services\Printing\CurrentDevice::class);
    }

    public function boot(): void
    {
        // Catch lazy loading, silently discarded attributes and missing attributes outside production.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Per-account lockout (5 attempts / 15 min) lives in AuthController; this limits sprays across accounts.
        RateLimiter::for('pin-login', fn (Request $request) => [
            Limit::perMinute(20)->by('ip:'.$request->ip()),
            Limit::perMinute(10)->by('user:'.strtolower((string) $request->input('username'))),
        ]);

        RateLimiter::for('setup', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        // A healthy agent makes about 60 calls a minute (poll every 1.5 s, plus results and heartbeats).
        RateLimiter::for('agent', fn (Request $request) => Limit::perMinute(600)->by('agent:'.($request->user()?->getKey() ?? $request->ip())));
        // A phone or tablet printing for its Bluetooth/USB printer asks every 2 s (and once per ticket to confirm).
        RateLimiter::for('device-print', fn (Request $request) => Limit::perMinute(240)->by('device-print:'.($request->user()?->getKey() ?? $request->ip())));
    }
}
