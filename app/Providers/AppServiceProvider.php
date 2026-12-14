<?php

namespace App\Providers;

use App\Services\SystemSettings;
use App\Support\LoginThrottle;
use App\Support\MariaDbConnectionBoundary;
use App\Support\Rendezvous\HbbsPresence;
use App\Support\Rendezvous\RelayPairing;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Both are configured from the environment and rebuilt per resolution, so a test (or
        // a console command) that changes the configuration gets the class it configured.
        $this->app->bind(HbbsPresence::class, fn (): HbbsPresence => HbbsPresence::fromConfig());
        $this->app->bind(RelayPairing::class, fn (): RelayPairing => RelayPairing::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        MariaDbConnectionBoundary::enforce($this->app);
        MariaDbConnectionBoundary::registerLiveGuard($this->app);
        $this->configureRateLimiting();

        // SMTP details saved on the settings screen fill whatever the environment leaves
        // unset. Applied when the mail manager is first built, so only mail-sending requests
        // pay for the lookup.
        $this->app->afterResolving('mail.manager', function (): void {
            $this->app->make(SystemSettings::class)->applyMailOverrides();
        });
    }

    /**
     * Brute-force protection for the client login endpoint (POST /api/login). Two layers:
     * a per-account+IP limit (the common online-guessing case) and a looser per-IP limit so
     * an attacker cannot simply cycle usernames from one host. Exceeding either returns the
     * {error} shape the RustDesk client surfaces (docs/modernization/16-response-contract.md §2.2).
     *
     * The admin web login is throttled separately, in-controller, so it can redirect back
     * with a form error instead of a JSON body (Admin\AuthController::login).
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('api-login', function (Request $request): array {
            $username = Str::lower((string) $request->input('username', ''));
            $tooMany = fn (): JsonResponse => response()->json(
                ['error' => 'Too many login attempts. Please wait a minute and try again.'],
                429,
            );

            // IPv6 callers are bucketed per /64 so address rotation inside one network does not
            // reset the limits. A per-account ceiling across all sources lives in LoginThrottle.
            $source = LoginThrottle::ipBucket($request->ip());

            return [
                Limit::perMinute(10)->by('rd-login-user:'.$username.'|'.$source)->response($tooMany),
                Limit::perMinute(30)->by('rd-login-ip:'.$source)->response($tooMany),
            ];
        });

        // Starting an OIDC device login inserts a pending row and performs outbound provider
        // discovery. A stock client starts one flow per sign-in click.
        RateLimiter::for('oidc-auth', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('rd-oidc-auth:'.LoginThrottle::ipBucket($request->ip()))
            ->response(fn (): JsonResponse => response()->json(
                ['error' => 'Too many sign-in attempts. Please wait a minute and try again.'],
                429,
            )));

        // The browser approval step for an OIDC device login.
        RateLimiter::for('oidc-confirm', fn (Request $request): Limit => Limit::perMinute(30)
            ->by('rd-oidc-confirm:'.LoginThrottle::ipBucket($request->ip())));

        // Unauthenticated device endpoints (heartbeat, sysinfo, enrolment). A coarse per-source
        // flood ceiling, separate from the login limiters. Idle clients heartbeat every 15 s and
        // every 3 s during a session, and whole offices share one NAT address, so the default
        // (600/min) is generous; raise it for very large fleets behind one address, 0 disables.
        RateLimiter::for('device-api', fn (Request $request): Limit => $this->perSourceLimit(
            $request,
            'rd-device-api',
            (int) config('rustdesk.device_api_per_minute', 600),
        ));

        // Audit ingestion keeps its fine-grained guard (App\Services\AuditIngestionGuard, which
        // answers the stock `{}`); this is only an outer flood ceiling above that guard's limits.
        RateLimiter::for('audit-api', fn (Request $request): Limit => $this->perSourceLimit(
            $request,
            'rd-audit-api',
            (int) config('rustdesk.audit_api_per_minute', 15000),
        ));

        // Public install links (`/s/<token>`). The visitor is anonymous by construction, so the
        // only thing that can be counted is the source address: every token shares one bucket, so
        // a script cannot spray guesses across addresses, and a person following a link never
        // comes close to the ceiling. An over-limit request gets a bare 429 and therefore learns
        // nothing about the token it tried.
        RateLimiter::for('install-share', fn (Request $request): Limit => Limit::perMinute(30)
            ->by('rd-install-share:'.LoginThrottle::ipBucket($request->ip())));

        // A switch-grant is sent once or twice per user switch and is fire-and-forget, so a source
        // that sends more is either broken or probing. Each accepted request writes an audit row,
        // which is exactly what a limiter has to bound.
        RateLimiter::for('switch-grant', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('rd-switch-grant:'.LoginThrottle::ipBucket($request->ip()))
            ->response(fn (): JsonResponse => response()->json(
                ['accepted' => false, 'server_time' => now()->getTimestamp()],
                429,
            )));
    }

    /**
     * A per-source (IPv4 address / IPv6 /64) one-minute limit that answers 429 with
     * Retry-After. A non-positive limit disables it.
     */
    private function perSourceLimit(Request $request, string $prefix, int $perMinute): Limit
    {
        if ($perMinute <= 0) {
            return Limit::none();
        }

        return Limit::perMinute($perMinute)
            ->by($prefix.':'.LoginThrottle::ipBucket($request->ip()))
            ->response(fn (Request $request, array $headers): JsonResponse => response()->json(
                ['error' => 'Too many requests. Please slow down.'],
                429,
                $headers,
            ));
    }
}
