<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\AuthenticationException;
use App\Http\Middleware\ApiAuth;
use App\Http\Middleware\CheckAdminPermission;
use App\Http\Middleware\RestrictSpecialOrderPortalToken;
use App\Http\Middleware\EnsureCustomerAccountCompleted;
use App\Http\Middleware\PreventUpdateCompletedOrder;
use App\Http\Middleware\VerifyOctopusApiToken;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Http\Middleware\HandleCors;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the Website/Dashboard servers may assert the real client IP via
        // X-Forwarded-For. Without this, Laravel sees the proxy IP for every
        // visitor, so all web users share one throttle bucket (e.g. login burns
        // the limit for everyone). Empty = trust nobody (safe default until the
        // IPs are set in .env). Never use '*' — that lets direct callers spoof IPs.
        $trustedProxies = array_values(array_filter(array_map(
            static fn ($ip) => is_string($ip) ? trim($ip) : '',
            [env('WEBSITE_SERVER_IP'), env('DASHBOARD_SERVER_IP')]
        )));
        $middleware->trustProxies(at: $trustedProxies);

        $middleware->alias([
            'admin.permission' => CheckAdminPermission::class,
            'special-order.portal' => RestrictSpecialOrderPortalToken::class,
            'api.auth' => ApiAuth::class,
            'prevent.update.completed.order' => PreventUpdateCompletedOrder::class,
            'customer.account.completed' => EnsureCustomerAccountCompleted::class,
            'octopus.token' => VerifyOctopusApiToken::class,
        ]);
        
        // Configure authentication for API
        $middleware->web(append: [
            EnsureFrontendRequestsAreStateful::class,
        ]);
        
        // Ensure API routes always return JSON
        $middleware->api(append: [
            HandleCors::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Handle unauthenticated API requests
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated. Please provide a valid token.',
                ], 401);
            }
        });
        
        // Handle validation errors for API
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $e->errors()
                ], 422);
            }
        });
        
        // Handle general exceptions for API
        $exceptions->render(function (\Throwable $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                // Check if it's an authentication-related error
                if (str_contains($e->getMessage(), 'Route [login] not defined') || 
                    str_contains($e->getMessage(), 'Unauthenticated') ||
                    $e instanceof AuthenticationException) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthenticated. Please provide a valid token.',
                    ], 401);
                }
                
                return response()->json([
                    'success' => false,
                    'message' => 'An error occurred',
                    'error' => config('app.debug') ? $e->getMessage() : 'Internal server error'
                ], 500);
            }
        });
    })->create();
