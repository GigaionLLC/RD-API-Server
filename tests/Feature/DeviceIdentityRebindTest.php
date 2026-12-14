<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Alarm;
use App\Models\AuthToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceIdentityChange;
use App\Models\User;
use App\Services\DeviceIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * A reinstall keeps the RustDesk ID and changes the uuid. The server used to ignore that silently,
 * which left the device unable to report forever; it now accepts the change when nothing can be
 * taken over, and refuses it loudly otherwise.
 */
class DeviceIdentityRebindTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'identity-admin', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    private function owner(): User
    {
        return User::create([
            'username' => 'identity-owner', 'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function ownerToken(User $owner, ?string $plain = 'owner-token-value', ?string $boundDevice = null): string
    {
        $plain ??= 'owner-token-value';

        AuthToken::create([
            'user_id' => $owner->id,
            'credential_version' => max(1, (int) $owner->credential_version),
            'rustdesk_id' => $boundDevice,
            'token' => $plain,
            'status' => AuthToken::STATUS_ACTIVE,
            'expires_at' => now()->addDay(),
        ]);

        return $plain;
    }

    public function test_an_unowned_device_may_rebind_on_its_own(): void
    {
        $device = Device::create([
            'rustdesk_id' => 'reinstalled-1', 'uuid' => 'old-machine-uuid', 'approved' => true,
            'hostname' => 'Reception',
        ]);

        $this->postJson('/api/heartbeat', [
            'id' => 'reinstalled-1', 'uuid' => 'fresh-machine-uuid', 'modified_at' => 0,
        ])->assertOk();

        $device->refresh();
        $this->assertSame('fresh-machine-uuid', $device->uuid);
        $this->assertTrue($device->is_online);
        $this->assertSame('Reception', $device->hostname, 'a rebind keeps the rest of the record');

        $change = DeviceIdentityChange::query()->sole();
        $this->assertSame(DeviceIdentityChange::REASON_REBIND, $change->reason);
        $this->assertSame('old-machine-uuid', $change->old_uuid);
        $this->assertSame('fresh-machine-uuid', $change->new_uuid);
        $this->assertSame('heartbeat', $change->source);
    }

    public function test_an_owned_device_is_refused_and_alarmed(): void
    {
        $owner = $this->owner();
        $device = Device::create([
            'rustdesk_id' => 'owned-1', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
        ]);

        $this->postJson('/api/heartbeat', [
            'id' => 'owned-1', 'uuid' => 'attacker-uuid', 'modified_at' => 0,
        ])->assertStatus(403);

        $device->refresh();
        $this->assertSame('owned-uuid', $device->uuid);
        $this->assertFalse($device->is_online);

        $this->assertSame(DeviceIdentityChange::REASON_REFUSED, DeviceIdentityChange::query()->sole()->reason);
        $alarm = Alarm::query()->sole();
        $this->assertSame(DeviceIdentity::ALARM_TYPE, $alarm->type);
        $this->assertStringContainsString('Identity change refused', (string) $alarm->message);
    }

    public function test_a_refusal_alarms_once_an_hour_rather_than_every_heartbeat(): void
    {
        $owner = $this->owner();
        Device::create([
            'rustdesk_id' => 'owned-2', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
        ]);

        foreach (range(1, 3) as $attempt) {
            $this->postJson('/api/heartbeat', [
                'id' => 'owned-2', 'uuid' => 'attacker-uuid', 'modified_at' => 0,
            ])->assertStatus(403);
        }

        // The client heartbeats every few seconds; one alarm and one refusal row per hour.
        $this->assertSame(1, Alarm::query()->count());
        $this->assertSame(1, DeviceIdentityChange::query()->count());

        // A different uuid is a different event, so it is not swallowed by the first throttle.
        Cache::flush();
        $this->postJson('/api/heartbeat', [
            'id' => 'owned-2', 'uuid' => 'second-attacker-uuid', 'modified_at' => 0,
        ])->assertStatus(403);
        $this->assertSame(2, Alarm::query()->count());
    }

    public function test_the_owners_own_token_authorises_the_rebind(): void
    {
        $owner = $this->owner();
        Device::create([
            'rustdesk_id' => 'owned-3', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
        ]);
        $plain = $this->ownerToken($owner);

        $this->postJson('/api/heartbeat', [
            'id' => 'owned-3', 'uuid' => 'rebuilt-uuid', 'modified_at' => 0,
        ], ['Authorization' => 'Bearer '.$plain])->assertOk();

        $this->assertSame('rebuilt-uuid', Device::query()->where('rustdesk_id', 'owned-3')->value('uuid'));
        $this->assertSame(0, Alarm::query()->count());
    }

    public function test_another_users_token_or_a_revoked_one_does_not(): void
    {
        $owner = $this->owner();
        $other = User::create([
            'username' => 'identity-other', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);
        Device::create([
            'rustdesk_id' => 'owned-4', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
        ]);
        $otherToken = $this->ownerToken($other, 'other-token-value');

        $this->postJson('/api/heartbeat', [
            'id' => 'owned-4', 'uuid' => 'rebuilt-uuid', 'modified_at' => 0,
        ], ['Authorization' => 'Bearer '.$otherToken])->assertStatus(403);

        $revoked = $this->ownerToken($owner, 'revoked-token-value');
        AuthToken::query()->where('user_id', $owner->id)->update(['status' => AuthToken::STATUS_REVOKED]);

        $this->postJson('/api/heartbeat', [
            'id' => 'owned-4', 'uuid' => 'rebuilt-uuid', 'modified_at' => 0,
        ], ['Authorization' => 'Bearer '.$revoked])->assertStatus(403);

        $this->assertSame('owned-uuid', Device::query()->where('rustdesk_id', 'owned-4')->value('uuid'));
    }

    public function test_sysinfo_refuses_a_takeover_with_403_and_reports_not_found(): void
    {
        $owner = $this->owner();
        $device = Device::create([
            'rustdesk_id' => 'owned-5', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id, 'hostname' => 'Finance',
        ]);

        $this->post('/api/sysinfo', [
            'id' => 'owned-5', 'uuid' => 'attacker-uuid', 'hostname' => 'Pwned', 'version' => '1.5.5',
        ])->assertStatus(403)->assertSee('ID_NOT_FOUND');

        // Nothing was written, not even the inventory fields.
        $this->assertSame('Finance', $device->refresh()->hostname);
        $this->assertSame('owned-uuid', $device->uuid);
    }

    public function test_sysinfo_accepts_a_rebind_for_an_unowned_device(): void
    {
        Device::create(['rustdesk_id' => 'reinstalled-2', 'uuid' => 'old-uuid', 'approved' => true]);

        $this->post('/api/sysinfo', [
            'id' => 'reinstalled-2', 'uuid' => 'new-uuid', 'hostname' => 'Warehouse PC', 'version' => '1.5.5',
        ])->assertOk()->assertSee('SYSINFO_UPDATED');

        $device = Device::query()->where('rustdesk_id', 'reinstalled-2')->sole();
        $this->assertSame('new-uuid', $device->uuid);
        $this->assertSame('Warehouse PC', $device->hostname);
    }

    public function test_an_administrator_can_open_a_bounded_rebind_window(): void
    {
        $owner = $this->owner();
        $device = Device::create([
            'rustdesk_id' => 'owned-6', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.devices.reset-identity', $device))
            ->assertRedirect(route('admin.devices.edit', $device));

        // The page shows the open window and the reason to press the button.
        $this->actingAs($admin)->get(route('admin.devices.edit', $device))
            ->assertOk()
            ->assertSee('Reset device identity')
            ->assertSee('Identity reset');

        $device->refresh();
        $this->assertNotNull($device->identity_reset_at);
        $this->assertSame($owner->id, $device->user_id, 'a reset never changes ownership');
        $this->assertSame(
            DeviceIdentityChange::REASON_ADMIN_RESET,
            DeviceIdentityChange::query()->sole()->reason,
        );
        $this->assertSame(1, ConsoleAudit::query()->where('route_name', 'admin.devices.reset-identity')->count());

        // The next upload may rebind, and the window is consumed by it.
        $this->postJson('/api/heartbeat', [
            'id' => 'owned-6', 'uuid' => 'rebuilt-uuid', 'modified_at' => 0,
        ])->assertOk();

        $device->refresh();
        $this->assertSame('rebuilt-uuid', $device->uuid);
        $this->assertNull($device->identity_reset_at);

        // A second change is refused again: the window was for one rebind.
        $this->postJson('/api/heartbeat', [
            'id' => 'owned-6', 'uuid' => 'third-uuid', 'modified_at' => 0,
        ])->assertStatus(403);
    }

    public function test_an_expired_reset_window_no_longer_authorises_a_rebind(): void
    {
        $owner = $this->owner();
        Device::create([
            'rustdesk_id' => 'owned-7', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
            'identity_reset_at' => now()->subMinutes(DeviceIdentity::REBIND_WINDOW_MINUTES + 1),
        ]);

        $this->postJson('/api/heartbeat', [
            'id' => 'owned-7', 'uuid' => 'rebuilt-uuid', 'modified_at' => 0,
        ])->assertStatus(403);
    }

    public function test_the_reset_is_permission_checked_and_scoped(): void
    {
        $owner = $this->owner();
        $device = Device::create([
            'rustdesk_id' => 'owned-8', 'uuid' => 'owned-uuid', 'approved' => true,
            'user_id' => $owner->id,
        ]);

        // A delegate whose device permission does not cover this device.
        $delegate = User::create([
            'username' => 'identity-delegate', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);
        $role = AdminRole::create([
            'name' => 'Identity delegate', 'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [], 'perms' => ['devices.view', 'devices.edit'],
        ]);
        $delegate->adminRoles()->attach($role);

        $this->actingAs($delegate)
            ->post(route('admin.devices.reset-identity', $device))
            ->assertForbidden();

        $this->assertNull($device->refresh()->identity_reset_at);
    }
}
