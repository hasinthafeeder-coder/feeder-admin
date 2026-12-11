<?php

use Feeder\Core\Authorization\Middleware\PermissionMiddleware;
use Feeder\Core\Http\Middleware\EnsurePortalAccountAccessible;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'portal.account.accessible' => EnsurePortalAccountAccessible::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Preserve JSON error payloads for web routes that opt in via Accept / XHR
        // (e.g. Admin Courier Payment Update preview), while keeping api/* JSON too.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->expectsJson() || $request->is('api/*'),
        );
    })->create();
