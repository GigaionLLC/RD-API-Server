<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AuditConn;
use App\Models\Device;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The JSON endpoints behind the console's live refresh.
 *
 * A polled endpoint is still an endpoint: it has to enforce the same permission and the same
 * scope as the page it feeds, and it has to return the same data. These tests pin both, because
 * a live refresh that quietly widens access is worse than a stale table — nobody looks at a
 * background request.
 */
class LiveStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_poll_any_live_endpoint(): void
    {
        $this->getJson(route('admin.dashboard.live'))->assertUnauthorized();
        $this->getJson(route('admin.devices.live'))->assertUnauthorized();
        $this->getJson(route('admin.sessions.live'))->assertUnauthorized();
    }

    public function test_a_user_without_the_permission_is_refused(): void
    {
        // A delegate holding an unrelated permission reaches the console but not these pages:
        // the polled endpoints are guarded by the same `permission:` middleware as the pages.
        $group = Group::create(['name' => 'Unrelated access', 'type' => Group::TYPE_DEFAULT]);
        $delegate = $this->viewer($group, ['users.view']);

        $this->actingAs($delegate)->getJson(route('admin.dashboard.live'))->assertForbidden();
        $this->actingAs($delegate)->getJson(route('admin.devices.live'))->assertForbidden();
        $this->actingAs($delegate)->getJson(route('admin.sessions.live'))->assertForbidden();

        // A browser navigation redirects with a flash message instead, which is the console's
        // existing convention for a delegated admin who lacks an area.
        $this->actingAs($delegate)->get(route('admin.devices.live'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHasErrors('permission');
    }

    public function test_the_dashboard_tiles_match_the_page(): void
    {
        Device::create(['rustdesk_id' => 'd1', 'uuid' => 'u1', 'is_online' => true, 'online_until' => now()->addMinute()]);
        Device::create(['rustdesk_id' => 'd2', 'uuid' => 'u2', 'is_online' => false]);

        $res = $this->actingAs($this->admin())->getJson(route('admin.dashboard.live'))->assertOk();

        $tiles = collect($res->json('tiles'))->keyBy('key');

        // beta.6's failed sign-ins card is a tile too, so the polled set matches the rendered set.
        $this->assertSame(['devices', 'online', 'users', 'sessions', 'signins'], $tiles->keys()->all());
        $this->assertSame('2', $tiles['devices']['value']);
        $this->assertSame('1', $tiles['online']['value']);
        $this->assertNotNull($res->json('generated_at'));
    }

    public function test_the_device_list_refresh_is_scoped_like_the_page(): void
    {
        $group = Group::create(['name' => 'Delegated fleet', 'type' => Group::TYPE_DEFAULT]);

        $viewer = $this->viewer($group, ['devices.view']);

        // Owned by the delegate: inside the role's scope. The second device belongs to nobody,
        // so it is outside it.
        $mine = Device::create([
            'rustdesk_id' => 'mine-1', 'uuid' => 'mine-1', 'user_id' => $viewer->id,
            'is_online' => true, 'online_until' => now()->addMinute(),
        ]);
        Device::create(['rustdesk_id' => 'theirs-1', 'uuid' => 'theirs-1']);

        $rows = $this->actingAs($viewer)->getJson(route('admin.devices.live'))->assertOk()->json('rows');

        $this->assertSame(['mine-1'], array_column($rows, 'id'));
        $this->assertTrue($rows[0]['online']);
        $this->assertSame($mine->rustdesk_id, $rows[0]['id']);
    }

    public function test_the_device_list_refresh_honours_the_current_filter(): void
    {
        Device::create(['rustdesk_id' => 'online-1', 'uuid' => 'online-1', 'is_online' => true, 'online_until' => now()->addHour()]);
        Device::create(['rustdesk_id' => 'offline-1', 'uuid' => 'offline-1', 'is_online' => false]);

        $res = $this->actingAs($this->admin())
            ->getJson(route('admin.devices.live', ['status' => 'offline']))
            ->assertOk();

        $this->assertSame(['offline-1'], array_column($res->json('rows'), 'id'));
        $this->assertSame(1, $res->json('total'));
    }

    public function test_the_session_refresh_lists_open_connections_only(): void
    {
        Device::create(['rustdesk_id' => 'peer-a', 'uuid' => 'peer-a', 'hostname' => 'Workshop PC']);

        AuditConn::create(['action' => AuditConn::ACTION_NEW, 'conn_id' => 7, 'peer_id' => 'peer-a', 'type' => 0, 'from_name' => 'Ops']);
        // Still open.
        $open = AuditConn::create(['action' => AuditConn::ACTION_NEW, 'conn_id' => 8, 'peer_id' => 'peer-b', 'type' => 1]);
        // Opened and closed again: not a live session.
        AuditConn::create(['action' => AuditConn::ACTION_NEW, 'conn_id' => 9, 'peer_id' => 'peer-c', 'type' => 0]);
        AuditConn::create(['action' => AuditConn::ACTION_CLOSE, 'conn_id' => 9, 'peer_id' => 'peer-c']);

        $res = $this->actingAs($this->admin())->getJson(route('admin.sessions.live'))->assertOk();

        $rows = collect($res->json('rows'))->keyBy('conn_id');
        $this->assertTrue($rows->has(7));
        $this->assertTrue($rows->has(8));
        $this->assertFalse($rows->has(9));
        $this->assertSame('Workshop PC', $rows[7]['host']);
        $this->assertSame('File Transfer', $rows[8]['type']);
        $this->assertSame(2, $res->json('total'));
        $this->assertTrue($res->json('can_disconnect'));
        $this->assertSame($open->conn_id, $rows[8]['conn_id']);

        // Rows are rebuilt from this payload, so every field the table shows has to be in it.
        foreach (['peer_id', 'conn_id', 'host', 'from', 'ip', 'type', 'started'] as $field) {
            $this->assertArrayHasKey($field, $rows[7], 'A rebuilt session row is missing '.$field);
        }
    }

    public function test_a_view_only_delegate_cannot_disconnect_from_a_refreshed_row(): void
    {
        $group = Group::create(['name' => 'Session watchers', 'type' => Group::TYPE_DEFAULT]);
        $viewer = $this->viewer($group, ['sessions.view']);

        $this->actingAs($viewer)
            ->getJson(route('admin.sessions.live'))
            ->assertOk()
            ->assertJsonPath('can_disconnect', false);
    }

    public function test_the_refresh_is_never_cached_by_a_shared_proxy(): void
    {
        $admin = $this->admin();

        foreach (['admin.dashboard.live', 'admin.devices.live', 'admin.sessions.live'] as $route) {
            $res = $this->actingAs($admin)->get(route($route));
            $res->assertOk();
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'), $route);
        }
    }

    private function admin(): User
    {
        $user = User::create(['username' => 'live-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $user->is_admin = true;
        $user->save();

        return $user;
    }

    /**
     * A delegated administrator holding a scoped role rather than the full-admin flag.
     *
     * @param  list<string>  $perms
     */
    private function viewer(Group $membershipGroup, array $perms): User
    {
        $role = AdminRole::create([
            'name' => 'Live viewer',
            'type' => AdminRole::TYPE_GROUP,
            'scope' => [$membershipGroup->id],
            'perms' => $perms,
        ]);

        $viewer = User::create([
            'username' => 'live-viewer',
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
            'group_id' => $membershipGroup->id,
        ]);
        $viewer->adminRoles()->attach($role);

        return $viewer;
    }
}
