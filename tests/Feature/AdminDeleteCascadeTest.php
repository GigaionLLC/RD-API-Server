<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\DeployToken;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceGroupAccess;
use App\Models\Group;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Models\UserGroupAccess;
use App\Models\VerifyCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What a delete actually removes.
 *
 * The schema has no foreign keys on `devices.user_id`, `devices.device_group_id`,
 * `devices.strategy_id`, `users.group_id` or the access/assignment tables, so every admin delete
 * has to clean up the rows that pointed at the object itself. The confirmation dialogs list those
 * side effects by name ("3 devices become ungrouped", "their tokens are revoked"), which makes
 * the cleanup a promise to the operator, not an implementation detail: these tests fail if the
 * dialog keeps saying something the controller stopped doing.
 */
class AdminDeleteCascadeTest extends TestCase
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

    private function user(string $name = 'member'): User
    {
        return User::create([
            'username' => $name.uniqid(),
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function strategy(string $name, array $attributes = []): Strategy
    {
        return Strategy::create(array_merge([
            'name' => $name,
            'enabled' => true,
            'options' => ['enable-clipboard' => 'Y'],
            'extra' => [],
            'modified_at' => 1782181674,
        ], $attributes));
    }

    private function device(User $owner, string $rustdeskId, array $attributes = []): Device
    {
        return Device::create(array_merge([
            'rustdesk_id' => $rustdeskId,
            'uuid' => 'uuid-'.$rustdeskId,
            'hostname' => $rustdeskId,
            'user_id' => $owner->id,
        ], $attributes));
    }

    public function test_deleting_a_device_group_ungroups_its_devices_and_drops_its_grants(): void
    {
        $admin = $this->admin();
        $owner = $this->user();
        $group = DeviceGroup::create(['name' => 'Factory floor']);
        $userGroup = Group::create(['name' => 'Field engineers']);

        $first = $this->device($owner, 'alpha', ['device_group_id' => $group->id]);
        $second = $this->device($owner, 'beta', ['device_group_id' => $group->id]);
        $elsewhere = $this->device($owner, 'gamma', ['device_group_id' => null]);

        DeviceGroupAccess::create(['group_id' => $userGroup->id, 'device_group_id' => $group->id]);
        $strategy = $this->strategy('Locked down');
        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE_GROUP,
            'target_id' => $group->id,
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.device-groups.destroy', $group))
            ->assertRedirect(route('admin.device-groups.index'))
            ->assertSessionHas('status', 'Device group deleted. 2 devices are now ungrouped.');

        $this->assertDatabaseMissing('device_groups', ['id' => $group->id]);
        $this->assertNull($first->fresh()->device_group_id);
        $this->assertNull($second->fresh()->device_group_id);
        $this->assertSame(0, DeviceGroupAccess::query()->where('device_group_id', $group->id)->count());
        $this->assertSame(0, StrategyAssignment::query()
            ->where('target_type', StrategyAssignment::TARGET_DEVICE_GROUP)
            ->where('target_id', $group->id)
            ->count());
        // A device in no group keeps its null, and the strategy itself survives.
        $this->assertNull($elsewhere->fresh()->device_group_id);
        $this->assertDatabaseHas('strategies', ['id' => $strategy->id]);
    }

    public function test_deleting_a_device_group_with_one_device_says_one(): void
    {
        $admin = $this->admin();
        $owner = $this->user();
        $group = DeviceGroup::create(['name' => 'Office']);
        $this->device($owner, 'alpha', ['device_group_id' => $group->id]);

        $this->actingAs($admin)
            ->delete(route('admin.device-groups.destroy', $group))
            ->assertSessionHas('status', 'Device group deleted. 1 device is now ungrouped.');
    }

    public function test_deleting_a_user_group_ungroups_its_members_and_drops_both_grant_directions(): void
    {
        $admin = $this->admin();
        $group = Group::create(['name' => 'Support']);
        $peer = Group::create(['name' => 'Sales']);
        $third = Group::create(['name' => 'Billing']);

        $member = $this->user('member');
        $member->forceFill(['group_id' => $group->id])->save();
        $outsider = $this->user('outsider');

        // One grant points at the group as the holder, one as the target, one names neither.
        UserGroupAccess::create(['group_id' => $group->id, 'can_access_group_id' => $peer->id]);
        UserGroupAccess::create(['group_id' => $peer->id, 'can_access_group_id' => $group->id]);
        UserGroupAccess::create(['group_id' => $peer->id, 'can_access_group_id' => $third->id]);
        DeviceGroupAccess::create([
            'group_id' => $group->id,
            'device_group_id' => DeviceGroup::create(['name' => 'Warehouse'])->id,
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.groups.destroy', $group))
            ->assertRedirect(route('admin.groups.index'))
            ->assertSessionHas('status', 'Group deleted. 1 user is now ungrouped.');

        $this->assertDatabaseMissing('groups', ['id' => $group->id]);
        $this->assertNull($member->fresh()->group_id);
        $this->assertNull($outsider->fresh()->group_id);
        $this->assertSame(0, UserGroupAccess::query()
            ->where('group_id', $group->id)
            ->orWhere('can_access_group_id', $group->id)
            ->count());
        $this->assertSame(0, DeviceGroupAccess::query()->where('group_id', $group->id)->count());
        // The grant that names neither the group nor its members is untouched.
        $this->assertDatabaseHas('user_group_access', [
            'group_id' => $peer->id,
            'can_access_group_id' => $third->id,
        ]);
    }

    public function test_deleting_a_user_unassigns_devices_and_revokes_credentials(): void
    {
        $admin = $this->admin();
        $user = $this->user('doomed');
        $survivor = $this->user('survivor');

        $device = $this->device($user, 'alpha');
        $kept = $this->device($survivor, 'beta');

        AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => 1,
            'token' => 'token-'.uniqid(),
            'status' => AuthToken::STATUS_ACTIVE,
        ]);
        VerifyCode::create([
            'user_id' => $user->id,
            'credential_version' => 1,
            'type' => VerifyCode::TYPE_EMAIL,
            'uuid' => 'verify-'.uniqid(),
            'status' => VerifyCode::STATUS_ACTIVE,
        ]);
        DeployToken::create([
            'user_id' => $user->id,
            'credential_version' => 1,
            'token' => 'deploy-'.uniqid(),
        ]);

        $strategy = $this->strategy('Assigned to a person');
        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_USER,
            'target_id' => $user->id,
        ]);

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->delete(route('admin.users.destroy', $user))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('status', 'User deleted. Their devices are now unassigned and their tokens revoked.');

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        // The device survives with no owner: it is still a client that reports.
        $this->assertNull($device->fresh()->user_id);
        $this->assertSame($survivor->id, $kept->fresh()->user_id);
        // The token row stays as a revoked marker rather than disappearing mid-session.
        $this->assertSame(AuthToken::STATUS_REVOKED, (int) AuthToken::query()->where('user_id', $user->id)->value('status'));
        $this->assertSame(0, VerifyCode::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, DeployToken::query()->where('user_id', $user->id)->count());
        $this->assertSame(0, StrategyAssignment::query()
            ->where('target_type', StrategyAssignment::TARGET_USER)
            ->where('target_id', $user->id)
            ->count());
        $this->assertDatabaseHas('strategies', ['id' => $strategy->id]);
    }

    public function test_bulk_delete_cleans_up_the_same_rows_as_a_single_delete(): void
    {
        $admin = $this->admin();
        $first = $this->user('first');
        $second = $this->user('second');

        $deviceA = $this->device($first, 'alpha');
        $deviceB = $this->device($second, 'beta');

        $this->actingAs($admin)
            ->post(route('admin.users.bulk'), [
                'action' => 'delete',
                'ids' => [$first->id, $second->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Deleted 2 user(s). Their devices are now unassigned and their tokens revoked.');

        $this->assertSame(0, User::query()->whereIn('id', [$first->id, $second->id])->count());
        $this->assertNull($deviceA->fresh()->user_id);
        $this->assertNull($deviceB->fresh()->user_id);
    }

    public function test_deleting_a_strategy_releases_its_devices_onto_the_inherited_policy(): void
    {
        $admin = $this->admin();
        $owner = $this->user();
        $strategy = $this->strategy('Night shift');
        $default = $this->strategy('Default', ['is_default' => true]);

        $pinned = $this->device($owner, 'alpha', ['strategy_id' => $strategy->id]);
        $other = $this->device($owner, 'beta', ['strategy_id' => $default->id]);

        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE,
            'target_id' => $pinned->id,
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.strategies.destroy', $strategy))
            ->assertRedirect(route('admin.strategies.index'))
            ->assertSessionHas('status', 'Device policy deleted. 1 device now inherits its policy.');

        $this->assertDatabaseMissing('strategies', ['id' => $strategy->id]);
        $this->assertNull($pinned->fresh()->strategy_id);
        $this->assertSame($default->id, $other->fresh()->strategy_id);
        $this->assertSame(0, StrategyAssignment::query()->where('strategy_id', $strategy->id)->count());
    }

    public function test_deleting_a_device_drops_the_policy_assigned_to_it(): void
    {
        $admin = $this->admin();
        $owner = $this->user();
        $strategy = $this->strategy('Kiosk');
        $device = $this->device($owner, 'alpha');

        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE,
            'target_id' => $device->id,
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.devices.destroy', $device))
            ->assertRedirect(route('admin.devices.index'));

        $this->assertDatabaseMissing('devices', ['id' => $device->id]);
        $this->assertSame(0, StrategyAssignment::query()
            ->where('target_type', StrategyAssignment::TARGET_DEVICE)
            ->where('target_id', $device->id)
            ->count());
        // The policy outlives the device it was pinned to.
        $this->assertDatabaseHas('strategies', ['id' => $strategy->id]);
    }
}
