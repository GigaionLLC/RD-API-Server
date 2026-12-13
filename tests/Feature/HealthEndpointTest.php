<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * GET /healthz — the container/load-balancer probe. It answers 200 only when the database
 * answers, 503 otherwise, and never describes the failure.
 */
class HealthEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_healthz_pings_the_database_and_answers_ok(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->get('/healthz')->assertOk();

        $response->assertExactJson(['status' => 'ok']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $queries = array_map(
            static fn (array $query): string => strtolower(trim((string) $query['query'])),
            DB::getQueryLog(),
        );
        DB::disableQueryLog();

        $this->assertContains('select 1', $queries, 'The health endpoint must actually reach the database.');
    }

    public function test_healthz_answers_503_without_disclosing_the_failure(): void
    {
        Log::spy();

        // A connection that is guaranteed to refuse: the probe must survive the driver
        // exception and answer 503 instead of a 500 error page.
        config()->set('database.connections.healthz_probe', [
            'driver' => 'mariadb',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'unreachable',
            'username' => 'unreachable',
            'password' => 'unreachable',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'options' => [\PDO::ATTR_TIMEOUT => 1],
        ]);
        DB::purge('healthz_probe');

        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('healthz_probe');

        try {
            $response = $this->get('/healthz')->assertStatus(503);
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('healthz_probe');
        }

        $response->assertExactJson(['status' => 'unavailable']);

        $body = (string) $response->getContent();
        $needles = ['SQLSTATE', 'select 1', 'mariadb', '127.0.0.1', 'unreachable', 'Connection refused', 'Exception'];
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $body, "The health response leaked '{$needle}'.");
        }

        // The failure is recorded for operators, without the driver message.
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_healthz_is_outside_the_session_middleware_group(): void
    {
        $route = Route::getRoutes()->getByName('healthz');
        $this->assertNotNull($route);

        $middleware = app('router')->gatherRouteMiddleware($route);

        $this->assertNotContains(StartSession::class, $middleware, 'A health probe must not start a session.');
        $this->assertNotContains(PreventRequestForgery::class, $middleware, 'A health probe must not require a CSRF token.');
        $this->assertContains(SecurityHeaders::class, $middleware, 'Baseline response headers apply to the probe too.');
    }

    /**
     * A HEALTHCHECK that runs a missing script, or a bare `curl` the runtime image does not
     * install, reports every container unhealthy and no test would notice.
     */
    public function test_the_runtime_image_probes_healthz(): void
    {
        $dockerfile = (string) file_get_contents(base_path('docker/Dockerfile.runtime'));

        $this->assertStringContainsString(
            'COPY docker/healthcheck.php /usr/local/bin/healthcheck.php',
            $dockerfile,
        );
        $this->assertMatchesRegularExpression(
            '#HEALTHCHECK[^\n]*\n\s+CMD \["php", "/usr/local/bin/healthcheck\.php"\]#',
            $dockerfile,
        );

        // The start period has to cover the entrypoint's first-boot migrations.
        $this->assertMatchesRegularExpression('#HEALTHCHECK[^\n]*--start-period=\d+s#', $dockerfile);

        $probe = (string) file_get_contents(base_path('docker/healthcheck.php'));
        $this->assertStringContainsString('127.0.0.1/healthz', $probe);
    }
}
