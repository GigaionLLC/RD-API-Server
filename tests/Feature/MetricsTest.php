<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Models\Webhook;
use App\Services\WebhookDnsResolver;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Prometheus /metrics: token-gated, cheap to scrape, and honest about what it reports.
 *
 * The counters are the part an operator relies on when something is going wrong, so these
 * tests check the values, not just that the endpoint answers: a counter that silently stops
 * incrementing turns every alert built on it into a rule that never fires.
 */
class MetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_without_a_token(): void
    {
        config(['rustdesk.metrics_token' => '']);

        $this->get('/metrics')->assertNotFound();
    }

    public function test_requires_the_bearer_token(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);

        $this->get('/metrics')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer wrong')->get('/metrics')->assertStatus(401);
    }

    public function test_exposes_snapshotted_gauges_with_a_valid_token(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);
        Device::create(['rustdesk_id' => 'd1', 'uuid' => 'u1', 'is_online' => true, 'online_until' => now()->addMinute()]);
        Device::create(['rustdesk_id' => 'd2', 'uuid' => 'u2', 'is_online' => false]);
        User::create(['username' => 'metrics-user', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);

        $this->artisan('metrics:snapshot')->assertSuccessful();

        $res = $this->scrape();

        $res->assertOk();
        $this->assertStringContainsString('text/plain', (string) $res->headers->get('Content-Type'));
        $body = (string) $res->getContent();
        $this->assertStringContainsString('rustdesk_up 1', $body);
        $this->assertStringContainsString('rustdesk_devices_total 2', $body);
        $this->assertStringContainsString('rustdesk_devices_online 1', $body);
        $this->assertStringContainsString('rustdesk_users_total 1', $body);
        $this->assertStringContainsString('# TYPE rustdesk_devices_total gauge', $body);
        $this->assertStringContainsString('(sampled by metrics:snapshot)', $body);
    }

    public function test_a_scrape_runs_no_database_queries(): void
    {
        // The reason the gauges are sampled: a scraper every five seconds must not add a
        // COUNT query — or a device sweep — to the database, least of all during an incident.
        config(['rustdesk.metrics_token' => 's3cret']);
        $this->artisan('metrics:snapshot')->assertSuccessful();

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->scrape()->assertOk();

        $this->assertSame([], DB::getQueryLog(), 'the metrics endpoint must read only the cache');
    }

    public function test_gauges_are_absent_until_the_first_snapshot(): void
    {
        // Reporting "0 devices" for a deployment whose scheduler has never run would be a lie
        // that hides the real fault, so the gauge is absent and the alert fires on the
        // scheduler timestamp instead.
        config(['rustdesk.metrics_token' => 's3cret']);

        $body = (string) $this->scrape()->assertOk()->getContent();

        $this->assertStringNotContainsString('rustdesk_devices_total', $body);
        $this->assertStringContainsString('rustdesk_scheduler_last_run_timestamp_seconds 0', $body);
    }

    public function test_the_scheduler_timestamp_is_published_by_the_snapshot(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);
        $this->travelTo(now()->setTimestamp(1_700_000_000));

        $this->artisan('metrics:snapshot')->assertSuccessful();

        $this->assertStringContainsString(
            'rustdesk_scheduler_last_run_timestamp_seconds 1700000000',
            (string) $this->scrape()->getContent(),
        );
    }

    public function test_build_info_carries_the_version(): void
    {
        config(['rustdesk.metrics_token' => 's3cret', 'app.version' => '9.9.9-test']);

        $this->assertStringContainsString(
            'rustdesk_build_info{version="9.9.9-test"} 1',
            (string) $this->scrape()->getContent(),
        );
    }

    public function test_every_counter_series_is_exposed_before_its_first_event(): void
    {
        // Zero-value series keep a dashboard query and an `increase(...) == 0` alert working on
        // a deployment that has not seen the event yet.
        config(['rustdesk.metrics_token' => 's3cret']);

        $body = (string) $this->scrape()->getContent();

        foreach ([
            'rustdesk_http_requests_total{group="console",status="2xx"} 0',
            'rustdesk_http_requests_total{group="api",status="5xx"} 0',
            'rustdesk_login_attempts_total{result="failure"} 0',
            'rustdesk_client_heartbeats_total 0',
            'rustdesk_webhook_delivery_failures_total{type="discord"} 0',
        ] as $series) {
            $this->assertStringContainsString($series, $body);
            $name = (string) preg_split('/[ {]/', $series)[0];
            $this->assertStringContainsString('# TYPE '.$name.' counter', $body);
        }
    }

    public function test_requests_are_counted_by_surface_and_status_class(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);

        $this->get('/admin/login')->assertOk();
        $this->get('/admin/devices')->assertRedirect();  // guest → login redirect (3xx)
        $this->get('/api/version')->assertOk();

        $body = (string) $this->scrape()->getContent();

        $this->assertStringContainsString('rustdesk_http_requests_total{group="auth",status="2xx"} 1', $body);
        $this->assertStringContainsString('rustdesk_http_requests_total{group="console",status="3xx"} 1', $body);
        $this->assertStringContainsString('rustdesk_http_requests_total{group="api",status="2xx"} 1', $body);
    }

    public function test_scrapes_of_the_monitoring_endpoints_are_not_counted(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);

        $this->scrape()->assertOk();
        $this->get('/healthz')->assertOk();

        $body = (string) $this->scrape()->getContent();

        $this->assertStringContainsString('rustdesk_http_requests_total{group="other",status="2xx"} 0', $body);
    }

    public function test_a_login_attempt_is_counted_with_its_outcome(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);
        User::create(['username' => 'metrics-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);

        $this->post('/api/login', ['username' => 'metrics-admin', 'password' => 'wrong-password'])->assertOk();
        $this->post('/api/login', ['username' => 'metrics-admin', 'password' => 'secret12345'])->assertOk();

        $body = (string) $this->scrape()->getContent();

        $this->assertStringContainsString('rustdesk_login_attempts_total{result="failure"} 1', $body);
        $this->assertStringContainsString('rustdesk_login_attempts_total{result="success"} 1', $body);
    }

    public function test_client_heartbeats_are_counted(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);

        $this->post('/api/heartbeat', ['id' => 'unknown-device', 'uuid' => 'nope'])->assertOk();

        $this->assertStringContainsString(
            'rustdesk_client_heartbeats_total 1',
            (string) $this->scrape()->getContent(),
        );
    }

    public function test_a_failed_webhook_delivery_is_counted_by_format(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);

        // No external DNS in tests; this is the public destination the guard would resolve.
        $this->mock(WebhookDnsResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->andReturn(['8.8.8.8']);
        });
        Http::fake(['discord.com/*' => Http::response('nope', 500)]);

        $hook = Webhook::create([
            'name' => 'Discord ops',
            'type' => Webhook::TYPE_DISCORD,
            'url' => 'https://discord.com/api/webhooks/123/token',
            'events' => ['alarm.raised'],
            'enabled' => true,
        ]);

        $this->assertFalse(app(WebhookService::class)->deliver($hook, 'alarm.raised', ['peer_id' => '1']));
        $this->assertFalse(app(WebhookService::class)->deliver($hook, 'alarm.raised', ['peer_id' => '2']));

        $this->assertStringContainsString(
            'rustdesk_webhook_delivery_failures_total{type="discord"} 2',
            (string) $this->scrape()->getContent(),
        );
    }

    public function test_a_console_login_is_counted_when_it_succeeds(): void
    {
        config(['rustdesk.metrics_token' => 's3cret']);
        $user = User::create(['username' => 'console-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $user->is_admin = true;
        $user->save();

        $this->post('/admin/login', ['username' => 'console-admin', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));

        $this->assertStringContainsString(
            'rustdesk_login_attempts_total{result="success"} 1',
            (string) $this->scrape()->getContent(),
        );
    }

    private function scrape(): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer s3cret')->get('/metrics');
    }
}
