<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AuditConn;
use App\Models\Device;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Session and destructive controls on the device list: a per-device Disconnect, a bulk Disconnect,
 * and a bulk Delete that has to be typed out.
 *
 * The disconnect side is not "mark it and hope": the server can only end a RustDesk connection by
 * naming its connection id in the *controlled* device's next heartbeat response, and the only record
 * of which connections are open is the audit stream (an `action: new` row with no later close). So
 * these tests assert what is queued for that device, which is the entire effect of the action here.
 */
class AdminDeviceSessionControlsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'admin'.uniqid(),
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function user(string $name, ?Group $group = null): User
    {
        return User::create([
            'username' => $name,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
            'group_id' => $group?->id,
        ]);
    }

    private function device(string $peerId, ?User $owner = null): Device
    {
        return Device::create([
            'rustdesk_id' => $peerId,
            'uuid' => 'uuid-'.$peerId,
            'hostname' => 'host-'.$peerId,
            'user_id' => $owner?->id,
            'approved' => true,
        ]);
    }

    private function connection(string $peerId, int $connId, string $action = AuditConn::ACTION_NEW): AuditConn
    {
        return AuditConn::create([
            'action' => $action,
            'conn_id' => $connId,
            'peer_id' => $peerId,
            'ip' => '10.0.0.1',
        ]);
    }

    /**
     * A delegate scoped to one group, plus an in-scope and an out-of-scope device.
     *
     * @return array{User, Device, Device}
     */
    private function scopedFixture(array $permissions): array
    {
        $inside = Group::create(['name' => 'Inside', 'type' => Group::TYPE_DEFAULT]);
        $outside = Group::create(['name' => 'Outside', 'type' => Group::TYPE_DEFAULT]);
        $delegate = $this->user('delegate', $inside);
        $delegate->adminRoles()->attach(AdminRole::create([
            'name' => 'Scoped',
            'type' => AdminRole::TYPE_GROUP,
            'scope' => [$inside->id],
            'perms' => $permissions,
        ]));

        return [
            $delegate,
            $this->device('inside-peer', $this->user('inside-owner', $inside)),
            $this->device('outside-peer', $this->user('outside-owner', $outside)),
        ];
    }

    public function test_per_device_disconnect_queues_every_live_connection(): void
    {
        $admin = $this->admin();
        $device = $this->device('peer-a');

        // 11 is open, 12 is open and then closed, 13 is open. Only 11 and 13 are live.
        $this->connection('peer-a', 11);
        $this->connection('peer-a', 12);
        $this->connection('peer-a', 12, AuditConn::ACTION_CLOSE);
        $this->connection('peer-a', 13);

        $this->actingAs($admin)
            ->post(route('admin.devices.disconnect', $device))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame([13, 11], Cache::get('rd:disconnect:peer-a'));
    }

    public function test_per_device_disconnect_with_nothing_open_queues_nothing(): void
    {
        $admin = $this->admin();
        $device = $this->device('idle-peer');

        $this->actingAs($admin)
            ->post(route('admin.devices.disconnect', $device))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertNull(Cache::get('rd:disconnect:idle-peer'));
    }

    public function test_per_device_disconnect_requires_the_session_permission(): void
    {
        // A group-scoped role that lists devices but not sessions: a `global` role would imply
        // every permission, so this has to be scoped to exercise the missing grant.
        $group = Group::create(['name' => 'Devices only', 'type' => Group::TYPE_DEFAULT]);
        $delegate = $this->user('device-manager', $group);
        $delegate->adminRoles()->attach(AdminRole::create([
            'name' => 'Device manager',
            'type' => AdminRole::TYPE_GROUP,
            'scope' => [$group->id],
            'perms' => ['devices.view', 'devices.edit'],
        ]));
        $device = $this->device('peer-b', $this->user('peer-b-owner', $group));
        $this->connection('peer-b', 21);

        $this->actingAs($delegate)
            ->post(route('admin.devices.disconnect', $device))
            ->assertForbidden();

        $this->assertNull(Cache::get('rd:disconnect:peer-b'));
    }

    public function test_per_device_disconnect_is_limited_to_the_actors_scope(): void
    {
        [$delegate, $inside, $outside] = $this->scopedFixture(['devices.view', 'sessions.view', 'sessions.edit']);
        $this->connection('outside-peer', 31);

        $this->actingAs($delegate)->post(route('admin.devices.disconnect', $outside))->assertForbidden();
        $this->assertNull(Cache::get('rd:disconnect:outside-peer'));

        $this->connection('inside-peer', 32);
        $this->actingAs($delegate)->post(route('admin.devices.disconnect', $inside))->assertRedirect();
        $this->assertSame([32], Cache::get('rd:disconnect:inside-peer'));
    }

    public function test_bulk_disconnect_queues_each_selected_device(): void
    {
        $admin = $this->admin();
        $first = $this->device('bulk-a');
        $second = $this->device('bulk-b');
        $this->connection('bulk-a', 41);
        $this->connection('bulk-b', 42);

        $this->actingAs($admin)
            ->post(route('admin.devices.disconnect-many'), ['ids' => [$first->id, $second->id]])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame([41], Cache::get('rd:disconnect:bulk-a'));
        $this->assertSame([42], Cache::get('rd:disconnect:bulk-b'));
    }

    public function test_bulk_disconnect_all_uses_the_active_list_filter(): void
    {
        $admin = $this->admin();
        $this->device('alpha-peer');
        $this->device('beta-peer');
        $this->connection('alpha-peer', 51);
        $this->connection('beta-peer', 52);

        $this->actingAs($admin)
            ->post(route('admin.devices.disconnect-many'), ['all' => 1, 'q' => 'alpha'])
            ->assertRedirect();

        $this->assertSame([51], Cache::get('rd:disconnect:alpha-peer'));
        $this->assertNull(Cache::get('rd:disconnect:beta-peer'), 'A bulk "all" must not reach a device the filter excluded.');
    }

    public function test_bulk_disconnect_requires_a_selection(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.devices.disconnect-many'), [])
            ->assertRedirect()
            ->assertSessionHasErrors('ids');
    }

    public function test_bulk_delete_requires_the_typed_word(): void
    {
        $admin = $this->admin();
        $first = $this->device('delete-a');
        $second = $this->device('delete-b');

        $this->actingAs($admin)
            ->delete(route('admin.devices.bulk-delete'), [
                'ids' => [$first->id, $second->id],
                'confirm' => 'delete',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('confirm');

        $this->assertModelExists($first);
        $this->assertModelExists($second);

        $this->actingAs($admin)
            ->delete(route('admin.devices.bulk-delete'), [
                'ids' => [$first->id, $second->id],
                'confirm' => 'DELETE',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
    }

    public function test_bulk_delete_is_limited_to_the_actors_scope(): void
    {
        [$delegate, $inside, $outside] = $this->scopedFixture(['devices.view', 'devices.edit']);

        $this->actingAs($delegate)
            ->delete(route('admin.devices.bulk-delete'), [
                'ids' => [$inside->id, $outside->id],
                'confirm' => 'DELETE',
            ])
            ->assertForbidden();

        $this->assertModelExists($inside);
        $this->assertModelExists($outside);
    }

    public function test_bulk_delete_all_respects_the_filter(): void
    {
        $admin = $this->admin();
        $matching = $this->device('match-peer');
        $other = $this->device('other-peer');

        $this->actingAs($admin)
            ->delete(route('admin.devices.bulk-delete'), [
                'all' => 1,
                'q' => 'match',
                'confirm' => 'DELETE',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertModelMissing($matching);
        $this->assertModelExists($other);
    }

    public function test_bulk_delete_without_a_selection_is_refused(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->delete(route('admin.devices.bulk-delete'), ['confirm' => 'DELETE'])
            ->assertRedirect()
            ->assertSessionHasErrors('ids');
    }
}
