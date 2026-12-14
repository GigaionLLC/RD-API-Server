<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\DeviceOnlineStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeServer;
use Tests\TestCase;

/**
 * What a device list says about a device when two sources disagree.
 *
 * The heartbeat is this deployment's own evidence and stays the default answer; with
 * `RUSTDESK_HBBS_PRESENCE` on, hbbs's peer map is asked as well and either source may call a
 * device online. These tests pin the three cases that matter — hbbs alone, heartbeat alone,
 * and the rendezvous server being unreachable — because each one is a different thing an
 * operator would otherwise misread as a broken page.
 */
class DevicePresenceTest extends TestCase
{
    use RefreshDatabase;

    private ?FakeServer $server = null;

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

    /**
     * @param  list<string>  $expected  the peers the server will be asked about, in request order
     * @param  list<string>  $online  the ones it answers online
     */
    private function hbbs(array $expected, array $online): FakeServer
    {
        return $this->server = FakeServer::start('hbbs-online.php', [
            implode(',', $expected),
            implode(',', $online),
        ]);
    }

    private function device(User $owner, string $peerId, bool $heartbeating): Device
    {
        $device = Device::create([
            'rustdesk_id' => $peerId,
            'uuid' => 'uuid-'.$peerId,
            'user_id' => $owner->id,
            'hostname' => 'host-'.$peerId,
        ]);

        $device->forceFill([
            'is_online' => $heartbeating,
            'online_until' => $heartbeating ? now()->addMinutes(5) : null,
            'last_online_at' => $heartbeating ? now() : null,
        ])->save();

        return $device;
    }

    public function test_a_device_hbbs_reports_online_is_online_without_a_heartbeat(): void
    {
        $hbbs = $this->hbbs(['111111111', '222222222'], ['111111111', '222222222']);
        config([
            'rustdesk.id_server' => '127.0.0.1:'.($hbbs->port() + 1),
            'rustdesk.hbbs_presence.enabled' => true,
        ]);

        $admin = $this->admin();
        $heartbeating = $this->device($admin, '111111111', heartbeating: true);
        $silent = $this->device($admin, '222222222', heartbeating: false);

        $statuses = DeviceOnlineStatus::statuses([$heartbeating, $silent]);

        $this->assertTrue($statuses['111111111']['online']);
        $this->assertSame(DeviceOnlineStatus::SOURCE_BOTH, $statuses['111111111']['source']);
        $this->assertTrue($statuses['222222222']['online'], 'hbbs says the silent peer is registered');
        $this->assertSame(DeviceOnlineStatus::SOURCE_HBBS, $statuses['222222222']['source']);

        $this->actingAs($admin)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('hbbs + heartbeat')
            ->assertSee('hbbs');
    }

    public function test_the_heartbeat_still_wins_when_hbbs_says_offline(): void
    {
        $hbbs = $this->hbbs(['333333333'], []);
        config([
            'rustdesk.id_server' => '127.0.0.1:'.($hbbs->port() + 1),
            'rustdesk.hbbs_presence.enabled' => true,
        ]);

        $admin = $this->admin();
        $device = $this->device($admin, '333333333', heartbeating: true);

        $statuses = DeviceOnlineStatus::statuses([$device]);

        $this->assertTrue($statuses['333333333']['online']);
        $this->assertFalse($statuses['333333333']['presence']);
        $this->assertSame(DeviceOnlineStatus::SOURCE_HEARTBEAT, $statuses['333333333']['source']);

        $this->actingAs($admin)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('heartbeat');
    }

    public function test_an_unreachable_hbbs_falls_back_to_the_heartbeat_without_failing_the_page(): void
    {
        // Bind and release a port so the number is free: connecting to it is refused at once,
        // which is what an hbbs that is down or unreachable does to this client.
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        config([
            'rustdesk.id_server' => '127.0.0.1:'.($port + 1),
            'rustdesk.hbbs_presence.enabled' => true,
        ]);

        $admin = $this->admin();
        $device = $this->device($admin, '444444444', heartbeating: true);

        $statuses = DeviceOnlineStatus::statuses([$device]);

        $this->assertTrue($statuses['444444444']['online']);
        $this->assertNull($statuses['444444444']['presence']);
        $this->assertSame(DeviceOnlineStatus::SOURCE_HEARTBEAT, $statuses['444444444']['source']);

        $this->actingAs($admin)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('heartbeat');
    }

    public function test_presence_off_leaves_the_page_exactly_as_it_was(): void
    {
        config([
            'rustdesk.id_server' => '127.0.0.1:21116',
            'rustdesk.hbbs_presence.enabled' => false,
        ]);

        $admin = $this->admin();
        $online = $this->device($admin, '555555555', heartbeating: true);

        $statuses = DeviceOnlineStatus::statuses([$online]);

        $this->assertTrue($statuses['555555555']['online']);
        $this->assertNull($statuses['555555555']['presence']);
        $this->assertSame(DeviceOnlineStatus::SOURCE_HEARTBEAT, $statuses['555555555']['source']);
        // A source label here would be a claim about a check that never ran, on every
        // deployment that never turned it on.
        $this->assertSame('', $statuses['555555555']['label']);

        $this->actingAs($admin)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('Online')
            ->assertDontSee('hbbs + heartbeat')
            ->assertDontSee('>hbbs<', false)
            ->assertDontSee('>heartbeat<', false);
    }
}
