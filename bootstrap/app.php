<?php

use App\Http\Middleware\ApiKeyAuth;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureCredentialVersion;
use App\Http\Middleware\EnsureSensitiveActionConfirmed;
use App\Http\Middleware\LogConsoleOperation;
use App\Http\Middleware\RustAuth;
use App\Http\Middleware\SecurityHeaders;
use App\Support\HashingBusyException;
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
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'me.account' => EnsureActiveAccount::class,
            'permission' => CheckPermission::class,
            'rustauth' => RustAuth::class,
            'console.audit' => LogConsoleOperation::class,
            // Re-confirm one factor before a change that hands out credentials, decides who may
            // administer the server, or takes an account away.
            'sensitive.confirm' => EnsureSensitiveActionConfirmed::class,
            'apikey' => ApiKeyAuth::class,
        ]);
        $middleware->authenticateSessions();
        $middleware->appendToGroup('web', EnsureCredentialVersion::class);
        $middleware->appendToGroup('web', SecurityHeaders::class);
        // The application is hosted at the root origin. Trust only the proxy headers needed for
        // the client chain and TLS scheme; Host supplies the public host and the HTTPS scheme
        // supplies its default port. Ignoring forwarded host/port/prefix prevents URL poisoning
        // when an otherwise trusted proxy passes an unexpected client header through.
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );
        // Unauthenticated admin requests go to the admin login page.
        $middleware->redirectGuestsTo('/admin/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        // No password-hashing slot freed up in time (App\Support\HashingConcurrency). That is
        // load, not a bug: answer 429 with the message instead of a stack trace. The client API
        // gets the {error} shape it already understands, the console gets the form error back so
        // the operator's typing is not lost.
        $exceptions->render(function (HashingBusyException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['error' => $e->getMessage()], 429);
            }

            return back()->withInput()->withErrors(['username' => $e->getMessage()]);
        });
    })->create();
