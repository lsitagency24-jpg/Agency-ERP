<?php

use App\Http\Middleware\AuthenticateApi;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SpaGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind the host's reverse proxy; list proxies explicitly via TRUSTED_PROXIES.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') ?: null);
        $middleware->web(append: [SecurityHeaders::class]);
        // Check the session before route-model binding so a guest always gets 401, never a 404.
        $middleware->prependToPriorityList(before: \Illuminate\Routing\Middleware\SubstituteBindings::class, prepend: AuthenticateApi::class);
        $middleware->alias([
            'auth.api' => AuthenticateApi::class,
            'permission' => RequirePermission::class,
            'spa' => SpaGuard::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // One neutral answer for "missing" and "not yours" so record existence is never leaked.
        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
            }
        });
    })->create();
