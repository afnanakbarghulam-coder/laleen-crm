<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO |
                Request::HEADER_X_FORWARDED_PREFIX |
                Request::HEADER_X_FORWARDED_AWS_ELB
        );

        $middleware->validateCsrfTokens(except: [
            'api/webhooks/shopify/*',
            'api/webhooks/ecommerce/*',
            'api/telegram/webhook',
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\EnsureActiveUser::class,
            \App\Http\Middleware\RestrictSalonStaffToPortal::class,
        ]);

        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
            'super-admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'module' => \App\Http\Middleware\EnsureModulePermission::class,
            'active' => \App\Http\Middleware\EnsureActiveUser::class,
            'portal-isolated' => \App\Http\Middleware\RestrictSalonStaffToPortal::class,
            'deny-social-media' => \App\Http\Middleware\DenySocialMediaRoles::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            $isCsrfMismatch = $e->getStatusCode() === 419
                || $e->getPrevious() instanceof TokenMismatchException;

            if (! $isCsrfMismatch) {
                return null;
            }

            // Preserve JSON 419 responses for AJAX/API calls (handled by window.LaleenCsrf auto-retry)
            if ($request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            if ($request->hasSession()) {
                $request->session()->regenerateToken();
            }

            $loginUrl = Route::has('login') ? route('login') : '/login';
            $redirect = redirect()
                ->to($loginUrl)
                ->with('status', 'Your session expired. Please sign in again.');

            if ($request->filled('email')) {
                $redirect->withInput($request->only('email', 'remember'));
            }

            return $redirect;
        });
    })->create();
