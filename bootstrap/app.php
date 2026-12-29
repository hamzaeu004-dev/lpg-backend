<?php

use Illuminate\Auth\AuthenticationException;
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
        // Hosting (Hostinger) sits behind a proxy: trust it so Laravel sees https and the real visitor IP
        $middleware->trustProxies(at: '*');

        // There is no login page in Laravel (the React app has it): never redirect API guests, return 401 instead
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');

        // Route permission check: ->middleware('permission:customers.create')
        $middleware->alias([
            'permission' => \App\Http\Middleware\CheckPermission::class,
            // A user tied to a branch always works in that branch
            'user.branch' => \App\Http\Middleware\UseUserBranch::class,
            // The same entry sent twice is saved once
            'once' => \App\Http\Middleware\IgnoreRepeatedRequest::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API errors (404, 401, 422, 500 ...) always come back as JSON, never as an HTML page
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Missing or expired token
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'status' => false,
                    'message' => 'Your session has ended. Please log in again.',
                ], 401);
            }
        });
    })->create();
