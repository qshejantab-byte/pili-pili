<?php

use App\Http\Middleware\EnforceSessionPolicy;
use App\Http\Middleware\EnsureAgent;
use App\Http\Middleware\IdentifyDevice;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->append(SecurityHeaders::class);
        $middleware->appendToGroup('api', SetLocale::class);
        $middleware->appendToGroup('api', IdentifyDevice::class);
        $middleware->appendToGroup('web', SetLocale::class);
        $middleware->alias([
            'permission' => RequirePermission::class,
            'pos.session' => EnforceSessionPolicy::class,
            'agent' => EnsureAgent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
