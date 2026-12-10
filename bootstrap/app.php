<?php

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
        // Laravel Cloud (and most hosts) sit behind a load balancer that ends HTTPS.
        // Trusting it makes Laravel build https:// links instead of http:// ones.
        $middleware->trustProxies(at: '*');

        // nosniff, frame and referrer protections, HTTPS-only once on https
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        // the whole site is closed for scheduled maintenance (SAHRA_MAINTENANCE=false opens it)
        $middleware->prepend(\App\Http\Middleware\MaintenanceGate::class);

        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'limit' => \App\Http\Middleware\Limit::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // every real server error and every refused (too many) request is counted for /api/health and the alerts
        $exceptions->report(function (\Throwable $e) {
            \App\Support\Health::count('5xx');
        });
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e) {
            \App\Support\Health::count('429');

            return null;
        });
    })->create();
