<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Support\ClientOptionCatalog;
use App\Support\ClientVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The supported client floor is visible and configurable, and never blocks a device.
 *
 * The floor exists so the server does not grow endpoints only pre-1.5 clients call. It is
 * advisory: an outdated client keeps heartbeating and receiving its strategy, because blocking it
 * would lock out a fleet that is halfway through an upgrade.
 */
class MinimumClientVersionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'floor-admin', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    public function test_the_config_default_is_the_catalog_floor(): void
    {
        // One source of truth: the same constant drives the "needs a newer client" badges on the
        // Strategy editor and the floor shown to administrators.
        $this->assertSame(ClientOptionCatalog::SUPPORTED_FLOOR, ClientVersion::floor());
        $this->assertSame('1.4.9', ClientVersion::floor());
        $this->assertSame(1004009, ClientVersion::floorKey());
    }

    public function test_a_configured_floor_wins_and_a_broken_value_falls_back(): void
    {
        config()->set('rustdesk.min_client_version', '1.5.2');
        $this->assertSame('1.5.2', ClientVersion::floor());
        $this->assertTrue(ClientVersion::isBelowFloor('1.5.1'));

        // A typo in an environment variable must not take the console down or invent a floor.
        config()->set('rustdesk.min_client_version', 'not-a-version');
        $this->assertSame(ClientOptionCatalog::SUPPORTED_FLOOR, ClientVersion::floor());
    }

    public function test_version_comparison_ignores_unknown_and_handles_the_parts(): void
    {
        $this->assertTrue(ClientVersion::isBelowFloor('1.4.8'));
        $this->assertFalse(ClientVersion::isBelowFloor('1.4.9'));
        $this->assertFalse(ClientVersion::isBelowFloor('1.5.5'));
        $this->assertFalse(ClientVersion::isBelowFloor('1.10.0'));
        // A trailing build suffix is normal on the client's version string.
        $this->assertTrue(ClientVersion::isBelowFloor('1.4.2+1'));
        // Unknown is unmeasured, not ancient.
        $this->assertFalse(ClientVersion::isBelowFloor(null));
        $this->assertFalse(ClientVersion::isBelowFloor(''));
        $this->assertNull(ClientVersion::sortKey('nightly'));
    }

    public function test_the_device_list_badges_and_filters_only_reported_old_clients(): void
    {
        $old = Device::create(['rustdesk_id' => 'old-client', 'uuid' => 'u-old', 'version' => '1.4.2', 'hostname' => 'Reception PC']);
        $current = Device::create(['rustdesk_id' => 'current-client', 'uuid' => 'u-new', 'version' => '1.5.5', 'hostname' => 'Workshop PC']);
        $unknown = Device::create(['rustdesk_id' => 'unreported-client', 'uuid' => 'u-none', 'hostname' => 'New PC']);

        $this->assertTrue($old->clientVersionBelowFloor());
        $this->assertFalse($current->clientVersionBelowFloor());
        $this->assertFalse($unknown->clientVersionBelowFloor());

        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('Client too old')
            ->assertSee('Client older than '.ClientVersion::floor());

        $filtered = $this->actingAs($admin)->get(route('admin.devices.index', ['status' => 'client_old']))
            ->assertOk()
            ->assertSee('old-client')
            ->assertDontSee('current-client')
            ->assertDontSee('unreported-client');

        $this->assertSame(1, $filtered->viewData('devices')->total());

        $csv = $this->actingAs($admin)->get(route('admin.devices.export', ['status' => 'client_old']))
            ->assertOk();
        $this->assertStringContainsString('client_version_state', (string) $csv->streamedContent());
        $this->assertStringContainsString('below '.ClientVersion::floor(), (string) $csv->streamedContent());
    }

    public function test_a_device_on_an_older_client_keeps_heartbeating_and_syncing(): void
    {
        $device = Device::create([
            'rustdesk_id' => 'old-client-2', 'uuid' => 'u-old-2',
            'version' => '1.3.9', 'approved' => true,
        ]);

        // Not blocked, not downgraded to an empty body: the floor is a report, not a gate.
        $this->postJson('/api/heartbeat', ['id' => 'old-client-2', 'uuid' => 'u-old-2', 'modified_at' => 0])
            ->assertOk();

        $this->assertTrue($device->refresh()->is_online);

        $this->post('/api/sysinfo', [
            'id' => 'old-client-2', 'uuid' => 'u-old-2', 'version' => '1.3.9', 'hostname' => 'Old box',
        ])->assertOk()->assertSee('SYSINFO_UPDATED');
    }

    public function test_the_install_and_connect_page_states_the_floor(): void
    {
        $this->actingAs($this->admin())->get(route('admin.client-config.index'))
            ->assertOk()
            ->assertSee('Clients must be RustDesk '.ClientVersion::floor().' or newer')
            ->assertSee('RUSTDESK_MIN_CLIENT_VERSION');
    }

    public function test_the_setup_guide_step_is_open_while_a_device_reports_an_old_client(): void
    {
        Device::create(['rustdesk_id' => 'old-client-3', 'uuid' => 'u-old-3', 'version' => '1.4.8']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.setup'))
            ->assertOk()
            ->assertSee('Clients are '.ClientVersion::floor().' or newer')
            ->assertSee('1 device reports a client older than '.ClientVersion::floor().'.');

        // Saved through the model, which is how every code path writes a reported version.
        Device::query()->each(static fn (Device $device) => $device->update(['version' => '1.5.5']));

        $this->actingAs($admin)->get(route('admin.setup'))
            ->assertOk()
            ->assertSee('Every device that reported a version runs '.ClientVersion::floor().' or newer.');
    }
}
