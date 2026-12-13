<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Services\StrategyService;
use App\Support\DevicePolicyOrigin;
use App\Support\PeerId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The devices list: the filter row (every value in the URL, whitelisted server-side), the policy
 * column that tells an operator a device is running the default policy, the grouped RustDesk ID,
 * and the approval count in the sidebar.
 */
class DeviceListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'admin'.uniqid(), 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    /** @param list<string> $permissions */
    private function delegate(array $permissions, ?Group $scopeGroup = null): User
    {
        $role = AdminRole::create([
            'name' => 'Delegate '.uniqid(),
            'type' => $scopeGroup === null ? AdminRole::TYPE_INDIVIDUAL : AdminRole::TYPE_GROUP,
            'scope' => $scopeGroup === null ? [] : [$scopeGroup->id],
            'perms' => $permissions,
        ]);

        $user = User::create([
            'username' => 'delegate'.uniqid(), 'password' => 'secret12345',
            'is_admin' => false, 'status' => User::STATUS_NORMAL,
            'group_id' => $scopeGroup?->id,
        ]);
        $user->adminRoles()->attach($role);

        return $user;
    }

    private function device(string $id, array $attributes = []): Device
    {
        return Device::create(array_merge([
            'rustdesk_id' => $id,
            'uuid' => 'uuid-'.$id,
            'hostname' => $id,
        ], $attributes));
    }

    public function test_every_filter_narrows_the_list_and_is_reflected_in_the_url(): void
    {
        $admin = $this->admin();
        $owner = User::create(['username' => 'owner-a', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $other = User::create(['username' => 'owner-b', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $group = DeviceGroup::create(['name' => 'Factory floor']);
        $otherGroup = DeviceGroup::create(['name' => 'Office']);

        $alpha = $this->device('alpha', [
            'user_id' => $owner->id, 'device_group_id' => $group->id,
            'os' => 'Windows 11', 'version' => '1.4.9',
            'last_online_at' => Carbon::now()->subMinutes(5),
        ]);
        $beta = $this->device('beta', [
            'user_id' => $other->id, 'device_group_id' => $otherGroup->id,
            'os' => 'macOS', 'version' => '1.3.9',
            'last_online_at' => Carbon::now()->subDays(20),
        ]);
        $gamma = $this->device('gamma', [
            'user_id' => $owner->id, 'device_group_id' => $group->id,
            'os' => 'Windows 11', 'version' => '1.4.9',
            'last_online_at' => Carbon::now()->subDays(45),
        ]);

        // Each case names the filter, the devices it should keep and the ones it must drop.
        // Rows are told apart by their edit link, which only a listed device renders.
        $cases = [
            ['filter' => ['owner' => (string) $owner->id], 'keep' => [$alpha, $gamma], 'drop' => [$beta]],
            ['filter' => ['group' => (string) $group->id], 'keep' => [$alpha, $gamma], 'drop' => [$beta]],
            ['filter' => ['os' => 'Windows 11'], 'keep' => [$alpha, $gamma], 'drop' => [$beta]],
            ['filter' => ['version' => '1.3.9'], 'keep' => [$beta], 'drop' => [$alpha, $gamma]],
            ['filter' => ['seen' => '24h'], 'keep' => [$alpha], 'drop' => [$beta, $gamma]],
            ['filter' => ['seen' => '7d'], 'keep' => [$alpha], 'drop' => [$beta, $gamma]],
            // 30 days or more ago: only the device that has been quiet longest.
            ['filter' => ['seen' => 'older'], 'keep' => [$gamma], 'drop' => [$alpha, $beta]],
        ];

        foreach ($cases as $case) {
            $query = http_build_query($case['filter']);
            $response = $this->actingAs($admin)->get(route('admin.devices.index').'?'.$query);

            $response->assertOk();
            foreach ($case['keep'] as $kept) {
                $response->assertSee(route('admin.devices.edit', $kept), false);
            }
            foreach ($case['drop'] as $dropped) {
                $response->assertDontSee(route('admin.devices.edit', $dropped), false);
            }
            // The toolbar keeps what was chosen, so the URL and the form agree.
            $this->assertMatchesRegularExpression(
                '/name="'.array_key_first($case['filter']).'"/',
                (string) $response->getContent(),
            );
            $response->assertSee('Reset filters');
        }
    }

    public function test_filtered_empty_and_truly_empty_say_different_things(): void
    {
        $admin = $this->admin();

        $empty = $this->actingAs($admin)->get(route('admin.devices.index'));
        $empty->assertOk();
        $empty->assertSee('No devices yet');
        $empty->assertSee("Devices appear here after a RustDesk client configured with this server's ID server and API address", false);
        $empty->assertSee(route('admin.client-config.index'), false);
        $empty->assertSee(route('admin.setup'), false);
        $empty->assertDontSee('No devices match these filters');

        $this->device('only-one', ['os' => 'Windows 11']);

        // A filter that can be offered but matches nothing: still "filtered empty", not "no
        // devices", and it says how to get back.
        $filtered = $this->actingAs($admin)->get(route('admin.devices.index').'?seen=1h');
        $filtered->assertOk();
        $filtered->assertSee('No devices match these filters');
        $filtered->assertDontSee('No devices yet');
        $filtered->assertSee('Reset filters');
    }

    public function test_unknown_filter_values_are_dropped_instead_of_breaking_the_page(): void
    {
        $admin = $this->admin();
        $this->device('alpha', ['os' => 'Windows 11']);
        $this->device('beta', ['os' => 'macOS']);

        // Values for the enumerated and id filters that could never be offered by the toolbar
        // are dropped, so the list is unfiltered rather than empty or an error.
        $response = $this->actingAs($admin)->get(
            route('admin.devices.index').'?seen=every-second&owner=abc&group=-4&status=sideways'
        );

        $response->assertOk();
        $response->assertSee('alpha');
        $response->assertSee('beta');
        $response->assertDontSee('Reset filters');
    }

    public function test_a_filter_value_can_never_put_markup_on_the_page(): void
    {
        $admin = $this->admin();
        $this->device('alpha', ['os' => 'Windows 11']);

        $response = $this->actingAs($admin)->get(
            route('admin.devices.index').'?os='.urlencode('<script>alert(1)</script>')
        );

        $response->assertOk();
        // An OS the toolbar never offered is dropped, so it is not echoed back either — not
        // raw (it would be a script tag) and not escaped (it would be a ghost filter).
        $response->assertDontSee('<script>alert(1)</script>', false);
        $response->assertDontSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $response->assertSee('alpha');
    }

    public function test_the_owner_filter_is_only_offered_to_someone_who_may_search_users(): void
    {
        $group = Group::create(['name' => 'Scope', 'type' => Group::TYPE_DEFAULT]);
        $this->device('in-scope', ['group_id' => $group->id]);
        $scoped = $this->delegate(['devices.view'], $group);

        $this->actingAs($scoped)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertDontSee('name="owner"', false);
    }

    public function test_the_owner_filter_is_offered_when_the_operator_may_search_users(): void
    {
        $group = Group::create(['name' => 'Scope', 'type' => Group::TYPE_DEFAULT]);
        $this->device('in-scope', ['group_id' => $group->id]);
        $scoped = $this->delegate(['devices.view', 'users.view'], $group);

        $this->actingAs($scoped)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertSee('name="owner"', false);
    }

    public function test_bulk_all_matching_respects_the_new_filters(): void
    {
        $admin = $this->admin();
        $group = DeviceGroup::create(['name' => 'Bulk group']);

        $this->device('windows-1', ['os' => 'Windows 11']);
        $this->device('windows-2', ['os' => 'Windows 11']);
        $this->device('mac-1', ['os' => 'macOS']);

        $this->actingAs($admin)->post(route('admin.devices.bulk'), [
            'all' => '1',
            'os' => 'Windows 11',
            'field' => 'device_group_id',
            'value' => $group->id,
        ])->assertRedirect();

        $this->assertSame($group->id, Device::where('rustdesk_id', 'windows-1')->value('device_group_id'));
        $this->assertSame($group->id, Device::where('rustdesk_id', 'windows-2')->value('device_group_id'));
        $this->assertNull(Device::where('rustdesk_id', 'mac-1')->value('device_group_id'));
    }

    public function test_the_policy_column_says_inherited_default_and_agrees_with_the_heartbeat_service(): void
    {
        $admin = $this->admin();
        $default = Strategy::create(['name' => 'Baseline', 'enabled' => true, 'is_default' => true, 'options' => [], 'modified_at' => 1]);
        $own = Strategy::create(['name' => 'Lab only', 'enabled' => true, 'options' => [], 'modified_at' => 1]);
        $forGroup = Strategy::create(['name' => 'Factory', 'enabled' => true, 'options' => [], 'modified_at' => 1]);
        $forOwner = Strategy::create(['name' => 'Support', 'enabled' => true, 'options' => [], 'modified_at' => 1]);

        $owner = User::create(['username' => 'policy-owner', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        $group = DeviceGroup::create(['name' => 'Factory floor']);

        $inherits = $this->device('inherits');
        $direct = $this->device('direct', ['strategy_id' => $own->id]);
        $byGroup = $this->device('by-group', ['device_group_id' => $group->id]);
        $byOwner = $this->device('by-owner', ['user_id' => $owner->id]);

        StrategyAssignment::create(['strategy_id' => $forGroup->id, 'target_type' => StrategyAssignment::TARGET_DEVICE_GROUP, 'target_id' => $group->id]);
        StrategyAssignment::create(['strategy_id' => $forOwner->id, 'target_type' => StrategyAssignment::TARGET_USER, 'target_id' => $owner->id]);

        $origin = new DevicePolicyOrigin(collect([$inherits, $direct, $byGroup, $byOwner]));

        $this->assertSame('Inherited (default)', $origin->label($inherits));
        $this->assertSame('Lab only', $origin->label($direct));
        $this->assertSame('Inherited (group) · Factory', $origin->label($byGroup));
        $this->assertSame('Inherited (owner) · Support', $origin->label($byOwner));

        // The column is display-only, so it must not disagree with what the client is pushed.
        $service = app(StrategyService::class);
        $this->assertSame($default->name, $service->resolveForDevice($inherits)?->name);
        $this->assertSame('Lab only', $service->resolveForDevice($direct)?->name);
        $this->assertSame('Factory', $service->resolveForDevice($byGroup)?->name);
        $this->assertSame('Support', $service->resolveForDevice($byOwner)?->name);

        $response = $this->actingAs($admin)->get(route('admin.devices.index'));
        $response->assertOk();
        $response->assertSee('Inherited (default)');
        $response->assertSee('Baseline');
    }

    public function test_a_disabled_strategy_counts_as_no_policy_on_the_list_and_in_the_service(): void
    {
        $offDirect = Strategy::create(['name' => 'Retired', 'enabled' => false, 'options' => [], 'modified_at' => 1]);
        $device = $this->device('retired', ['strategy_id' => $offDirect->id]);

        $origin = new DevicePolicyOrigin(collect([$device]));

        $this->assertSame('No policy', $origin->label($device));
        $this->assertNull(app(StrategyService::class)->resolveForDevice($device));
    }

    public function test_the_rustdesk_id_is_grouped_for_reading_and_copied_unbroken(): void
    {
        $this->assertSame('123 456 789', PeerId::grouped('123456789'));
        $this->assertSame('123456789', PeerId::plain('123456789'));
        $this->assertSame('1 234 567', PeerId::grouped('1234567'));
        $this->assertSame('abc-123', PeerId::grouped('abc-123'));
        $this->assertSame('', PeerId::grouped(''));

        $this->device('987654321');

        $response = $this->actingAs($this->admin())->get(route('admin.devices.index'));
        $response->assertOk();
        $response->assertSee('987 654 321');
        $response->assertSee('data-copy-text="987654321"', false);
    }

    public function test_the_sidebar_shows_how_many_devices_wait_for_approval(): void
    {
        $this->device('waiting-1', ['approved' => false]);
        $this->device('waiting-2', ['approved' => false]);
        $this->device('approved-1', ['approved' => true]);

        $response = $this->actingAs($this->admin())->get(route('admin.dashboard'));
        $response->assertOk();
        $response->assertSee('rd-nav__count', false);
        $response->assertSee('2<span class="visually-hidden"> waiting for approval', false);
    }

    public function test_the_approval_count_is_hidden_from_someone_who_cannot_open_the_queue(): void
    {
        $group = Group::create(['name' => 'Approval scope', 'type' => Group::TYPE_DEFAULT]);
        $this->device('waiting-1', ['approved' => false, 'group_id' => $group->id]);
        $scoped = $this->delegate(['devices.view'], $group);

        $this->actingAs($scoped)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertDontSee('rd-nav__count', false);
    }
}
