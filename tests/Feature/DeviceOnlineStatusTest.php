<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Services\DeviceOnlineStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Devices used to stay "online" forever: the heartbeat set is_online and nothing cleared it.
 * Each heartbeat now records online_until (wider when a strategy stretches the RustDesk 1.5.4
 * idle heartbeat interval) and DeviceOnlineStatus sweeps expired devices offline.
 */
class DeviceOnlineStatusTest extends TestCase
{
    use RefreshDatabase;

    private function deviceWithInterval(string $id, ?string $interval): Device
    {
        $device = Device::create(['rustdesk_id' => $id, 'uuid' => 'u-'.$id, 'approved' => true]);
        if ($interval !== null) {
            $strategy = Strategy::create([
                'name' => 'S-'.$id, 'enabled' => true,
                'options' => [DeviceOnlineStatus::IDLE_HEARTBEAT_OPTION => $interval],
                'modified_at' => 10,
            ]);
            StrategyAssignment::create([
                'strategy_id' => $strategy->id,
                'target_type' => StrategyAssignment::TARGET_DEVICE,
                'target_id' => $device->id,
            ]);
        }

        return $device;
    }

    private function heartbeat(Device $device): void
    {
        $this->postJson('/api/heartbeat', ['id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'modified_at' => 0])
            ->assertOk();
    }

    public function test_heartbeat_without_strategy_uses_the_configured_window(): void
    {
        config(['rustdesk.heartbeat.offline_after' => 120]);
        $this->freezeTime();
        $device = $this->deviceWithInterval('os-1', null);

        $this->heartbeat($device);

        $device->refresh();
        $this->assertTrue($device->is_online);
        $this->assertSame(now()->addSeconds(120)->getTimestamp(), $device->online_until?->getTimestamp());
    }

    public function test_a_stretched_idle_interval_widens_the_window(): void
    {
        config(['rustdesk.heartbeat.offline_after' => 120]);
        $this->freezeTime();
        $device = $this->deviceWithInterval('os-2', '300');

        $this->heartbeat($device);

        // two 300 s intervals plus the 30 s grace
        $this->assertSame(now()->addSeconds(630)->getTimestamp(), $device->refresh()->online_until?->getTimestamp());
    }

    public function test_the_interval_is_parsed_like_the_client(): void
    {
        $cases = [
            '' => 15, 'abc' => 15, '-5' => 15, '0' => 15, '10' => 15, ' 60 ' => 60, '+60' => 60,
            '0090' => 90, '300' => 300, '301' => 300, '999999' => 300, '18446744073709551615' => 300,
            '18446744073709551616' => 15, '1.5' => 15,
        ];
        foreach ($cases as $raw => $expected) {
            $strategy = new Strategy(['options' => [DeviceOnlineStatus::IDLE_HEARTBEAT_OPTION => (string) $raw]]);
            $this->assertSame($expected, DeviceOnlineStatus::idleHeartbeatSeconds($strategy), "value '{$raw}'");
        }
        $this->assertSame(15, DeviceOnlineStatus::idleHeartbeatSeconds(null));
    }

    public function test_the_sweep_marks_only_expired_devices_offline(): void
    {
        $this->freezeTime();
        $fresh = Device::create(['rustdesk_id' => 'os-f', 'uuid' => 'f', 'approved' => true, 'is_online' => true, 'online_until' => now()->addSeconds(30)]);
        $expired = Device::create(['rustdesk_id' => 'os-e', 'uuid' => 'e', 'approved' => true, 'is_online' => true, 'online_until' => now()->subSecond()]);
        $legacy = Device::create(['rustdesk_id' => 'os-l', 'uuid' => 'l', 'approved' => true, 'is_online' => true]);

        $this->assertSame(2, DeviceOnlineStatus::sweep(force: true));

        $this->assertTrue($fresh->refresh()->is_online);
        $this->assertFalse($expired->refresh()->is_online);
        $this->assertFalse($legacy->refresh()->is_online);
    }

    public function test_the_request_path_sweep_is_throttled(): void
    {
        Cache::flush();
        Device::create(['rustdesk_id' => 'os-t1', 'uuid' => 't1', 'approved' => true, 'is_online' => true, 'online_until' => now()->subMinute()]);
        $this->assertSame(1, DeviceOnlineStatus::sweep());

        Device::create(['rustdesk_id' => 'os-t2', 'uuid' => 't2', 'approved' => true, 'is_online' => true, 'online_until' => now()->subMinute()]);
        $this->assertSame(0, DeviceOnlineStatus::sweep(), 'a second sweep inside the throttle window is skipped');

        $this->travel(DeviceOnlineStatus::THROTTLE_SECONDS + 1)->seconds();
        $this->assertSame(1, DeviceOnlineStatus::sweep());
    }

    public function test_a_silent_device_drops_out_of_the_peer_list_status(): void
    {
        config(['rustdesk.heartbeat.offline_after' => 120]);
        Cache::flush();
        $device = $this->deviceWithInterval('os-p', null);
        $this->heartbeat($device);
        $this->assertTrue($device->refresh()->is_online);

        $this->travel(121)->seconds();
        Cache::flush(); // let the next request-path sweep run
        $this->artisan('devices:sweep-offline')->assertSuccessful();

        $this->assertFalse($device->refresh()->is_online);
    }

    public function test_a_heartbeat_inside_the_window_keeps_the_device_online(): void
    {
        config(['rustdesk.heartbeat.offline_after' => 120]);
        $device = $this->deviceWithInterval('os-k', '300');
        $this->heartbeat($device);

        // 1.5.4 client on a 300 s interval: silent for 5 minutes, still online.
        $this->travel(300)->seconds();
        DeviceOnlineStatus::sweep(force: true);
        $this->assertTrue($device->refresh()->is_online);
    }
}
