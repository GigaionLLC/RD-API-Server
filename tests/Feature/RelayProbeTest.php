<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Group;
use App\Models\User;
use App\Services\RelayProbeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeServer;
use Tests\TestCase;

/**
 * The relay check an administrator can run from the diagnostics page.
 *
 * What matters here is not that a working relay passes — the probe itself is covered against
 * a real socket in RelayPairingTest — but the boundary around it: only an administrator who
 * may change settings can start it, it dials the configured relay and nothing a request can
 * name, a loopback relay is refused rather than touched, and pressing it in a loop does not
 * become a way to hammer the relay.
 */
class RelayProbeTest extends TestCase
{
    use RefreshDatabase;

    private ?FakeServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'rustdesk.relay_server' => '127.0.0.1:21117',
            'rustdesk.relay_probe.allow_loopback' => false,
            'rustdesk.relay_probe.per_minute' => 6,
            // Generous compared with the 1.5 s the deployment ships: the stand-in relay is a
            // second PHP process, and a loaded test container can park it for longer than a
            // real hbbr on a LAN would ever need.
            'rustdesk.relay_probe.connect_timeout' => 15.0,
            'rustdesk.relay_probe.pair_timeout' => 15.0,
            'rustdesk.key' => base64_encode(str_repeat('k', 32)),
            'rustdesk.key_file' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    private function admin(): User
    {
        return User::create([
            'username' => 'operator',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    /** A delegated admin who may read settings but not change them. */
    private function settingsViewer(): User
    {
        $group = Group::create(['name' => 'Console', 'type' => Group::TYPE_DEFAULT]);
        $role = AdminRole::create([
            'name' => 'Settings reader',
            'type' => AdminRole::TYPE_GROUP,
            'scope' => [$group->id],
            'perms' => ['settings.view', 'devices.view'],
        ]);

        $viewer = User::create([
            'username' => 'viewer',
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
            'group_id' => $group->id,
        ]);
        $viewer->adminRoles()->attach($role);

        return $viewer;
    }

    public function test_a_guest_cannot_run_the_check(): void
    {
        $this->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_a_read_only_console_user_cannot_run_the_check(): void
    {
        $this->actingAs($this->settingsViewer())
            ->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertForbidden();
    }

    public function test_a_loopback_relay_is_refused_rather_than_probed(): void
    {
        config([
            'rustdesk.relay_server' => '127.0.0.1:21117',
            'rustdesk.relay_probe.allow_loopback' => false,
        ]);

        $response = $this->actingAs($this->admin())
            ->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertRedirect(route('admin.web-client.diagnostics'))
            ->assertSessionHas('relay_probe');

        $result = session('relay_probe');
        $this->assertSame(RelayProbeService::FAIL, $result['status']);
        $this->assertStringContainsString('loopback', $result['detail']);
        $this->assertStringContainsString('admin console', $result['detail']);
        $this->assertSame(0, $result['ms']);
    }

    public function test_a_pairing_relay_passes_when_the_deployment_opts_into_loopback(): void
    {
        $this->server = FakeServer::start('hbbr-relay.php', [base64_encode(str_repeat('k', 32))]);
        config([
            'rustdesk.relay_server' => '127.0.0.1:'.$this->server->port(),
            'rustdesk.relay_probe.allow_loopback' => true,
        ]);

        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertRedirect(route('admin.web-client.diagnostics'))
            ->assertSessionHas('relay_probe');

        $result = session('relay_probe');
        $this->assertSame(
            RelayProbeService::OK,
            $result['status'],
            (string) $result['detail'].' | ms='.$result['ms'].' | relay stderr: '.$this->server->errors(),
        );
        $this->assertSame('127.0.0.1:'.$this->server->port(), $result['target']);
        $this->assertGreaterThanOrEqual(0, $result['ms']);

        // The result is what the operator sees on the page they land on.
        $this->actingAs($admin)
            ->get(route('admin.web-client.diagnostics'))
            ->assertOk()
            ->assertSee('Relay round trip')
            ->assertSee('Check the relay');
    }

    public function test_a_relay_started_with_another_key_is_reported_as_a_key_mismatch(): void
    {
        $this->server = FakeServer::start('hbbr-relay.php', [base64_encode(str_repeat('z', 32))]);
        config([
            'rustdesk.relay_server' => '127.0.0.1:'.$this->server->port(),
            'rustdesk.relay_probe.allow_loopback' => true,
        ]);

        $this->actingAs($this->admin())
            ->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertRedirect(route('admin.web-client.diagnostics'))
            ->assertSessionHas('relay_probe');

        $result = session('relay_probe');
        $this->assertSame(RelayProbeService::FAIL, $result['status']);
        $this->assertStringContainsString('RUSTDESK_PUBLIC_KEY', $result['detail']);
    }

    public function test_an_unconfigured_relay_is_reported_without_dialling_anything(): void
    {
        config(['rustdesk.relay_server' => '']);

        $this->actingAs($this->admin())
            ->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertSessionHas('relay_probe');

        $result = session('relay_probe');
        $this->assertSame(RelayProbeService::FAIL, $result['status']);
        $this->assertStringContainsString('RUSTDESK_RELAY_SERVER', $result['detail']);
    }

    public function test_the_check_is_rate_limited_per_administrator(): void
    {
        config(['rustdesk.relay_probe.per_minute' => 2]);

        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertSessionHas('relay_probe');
        $this->actingAs($admin)->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertSessionHas('relay_probe');

        $this->actingAs($admin)->post(route('admin.web-client.diagnostics.relay-probe'))
            ->assertRedirect(route('admin.web-client.diagnostics'))
            ->assertSessionHas('relay_probe_error')
            ->assertSessionMissing('relay_probe');
    }
}
