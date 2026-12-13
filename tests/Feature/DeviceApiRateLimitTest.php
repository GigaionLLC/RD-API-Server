<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Per-source flood ceiling on the unauthenticated device endpoints: 429 + Retry-After past the
 * limit, per source address (IPv6 per /64), configurable and separate from the login limiters.
 */
class DeviceApiRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function heartbeat(string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/heartbeat', ['id' => 'nope', 'uuid' => 'nope', 'ver' => 1]);
    }

    public function test_default_ceiling_is_generous(): void
    {
        $this->assertSame(6000, (int) config('rustdesk.device_api_per_minute'));

        // A normal burst (e.g. 100 heartbeats from one NAT address) is never refused.
        for ($i = 0; $i < 100; $i++) {
            $this->assertNotSame(429, $this->heartbeat('192.0.2.10')->status());
        }
    }

    public function test_device_endpoints_answer_429_with_retry_after_past_the_ceiling(): void
    {
        config()->set('rustdesk.device_api_per_minute', 3);

        for ($i = 0; $i < 3; $i++) {
            $this->assertNotSame(429, $this->heartbeat('192.0.2.20')->status());
        }

        $response = $this->heartbeat('192.0.2.20')->assertStatus(429);
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $response->assertJsonStructure(['error']);

        // The bucket is shared by the other unauthenticated device routes from that source.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
            ->postJson('/api/sysinfo', [])->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
            ->postJson('/api/sysinfo_ver', [])->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
            ->postJson('/api/devices/cli', [])->assertStatus(429);

        // Other sources are unaffected.
        $this->assertNotSame(429, $this->heartbeat('192.0.2.21')->status());
    }

    public function test_ipv6_sources_share_a_64(): void
    {
        config()->set('rustdesk.device_api_per_minute', 2);

        $this->assertNotSame(429, $this->heartbeat('2001:db8:1:2::1')->status());
        $this->assertNotSame(429, $this->heartbeat('2001:db8:1:2::2')->status());
        $this->heartbeat('2001:db8:1:2::3')->assertStatus(429);
    }

    public function test_zero_disables_the_ceiling(): void
    {
        config()->set('rustdesk.device_api_per_minute', 0);

        for ($i = 0; $i < 20; $i++) {
            $this->assertNotSame(429, $this->heartbeat('192.0.2.30')->status());
        }
    }

    public function test_audit_routes_have_their_own_outer_ceiling(): void
    {
        config()->set('rustdesk.device_api_per_minute', 1);
        config()->set('rustdesk.audit_api_per_minute', 2);

        // The device ceiling does not apply to audit ingestion.
        $this->heartbeat('192.0.2.40');
        $this->heartbeat('192.0.2.40')->assertStatus(429);

        for ($i = 0; $i < 2; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40'])
                ->postJson('/api/audit/conn', [])->assertOk();
        }
        $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.40'])
            ->postJson('/api/audit/alarm', [])->assertStatus(429);
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    public function test_login_limiter_is_separate(): void
    {
        config()->set('rustdesk.device_api_per_minute', 1);

        $this->heartbeat('192.0.2.50');
        $this->heartbeat('192.0.2.50')->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->postJson('/api/login', ['username' => 'x', 'password' => 'y'])
            ->assertOk();
    }
}
