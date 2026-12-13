<?php

namespace App\Providers;

use App\Logging\RedactingLogManager;
use Illuminate\Support\ServiceProvider;

/**
 * Replaces the `log` binding with the manager that redacts credentials
 * (App\Logging\RedactingLogManager), so no channel can write a token or password to disk.
 *
 * Registered from bootstrap/providers.php. It re-registers the `log` singleton before any channel
 * resolves; the container drops the stale instance, so a logger resolved earlier is rebuilt with
 * the processor installed.
 */
class LoggingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('log', fn ($app) => new RedactingLogManager($app));
    }
}
