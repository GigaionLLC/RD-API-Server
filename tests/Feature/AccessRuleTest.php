<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\AdminRole;
use App\Models\Alarm;
use App\Models\AuditConn;
use App\Models\ControlRole;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\User;
use App\Services\AccessRuleService;
use App\Services\SessionAccessEnforcer;
use App\Support\AdminMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Connection rules: the evaluator's ordering, the after-the-fact enforcement on `/api/audit/conn`,
 * tester/enforcement parity, and the console permissions around the new pages.
 */
class AccessRuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'rule-admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function user(string $username, ?int $groupId = null): User
    {
        return User::create([
            'username' => $username,
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
            'group_id' => $groupId,
        ]);
    }

    /**
     * A delegated administrator holding exactly these permissions. The default role type is
     * `individual` on purpose: a `global` role implies every permission, which would make a
     * "view-only" delegate indistinguishable from a full administrator.
     */
    private function delegate(array $permissions, string $type = AdminRole::TYPE_INDIVIDUAL): User
    {
        $role = AdminRole::create([
            'name' => 'Rule viewer '.implode('-', $permissions),
            'type' => $type,
            'scope' => [],
            'perms' => $permissions,
        ]);

        $user = $this->user('delegate-'.implode('-', $permissions));
        $user->adminRoles()->attach($role);

        return $user;
    }

    private function device(string $rustdeskId, ?int $ownerId = null, ?int $groupId = null): Device
    {
        return Device::create([
            'rustdesk_id' => $rustdeskId,
            'uuid' => 'uuid-'.$rustdeskId,
            'user_id' => $ownerId,
            'device_group_id' => $groupId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rule(array $attributes): AccessRule
    {
        return AccessRule::create(array_merge([
            'name' => 'rule',
            'action' => AccessRule::ACTION_DENY,
            'priority' => 100,
            'enabled' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function reportSession(Device $target, array $extra = []): void
    {
        $this->postJson('/api/audit/conn', array_merge([
            'id' => $target->rustdesk_id,
            'uuid' => $target->uuid,
            'conn_id' => 42,
            'session_id' => 'session-42',
            'action' => 'new',
            'peer' => ['controller-device', 'Controller Laptop'],
            'ip' => '203.0.113.9',
        ], $extra))->assertOk();
    }

    public function test_default_action_allows_when_no_rule_matches(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');

        $decision = app(AccessRuleService::class)->evaluate($alice, $target);

        $this->assertTrue($decision->allowed);
        $this->assertNull($decision->matchedRule);
        $this->assertTrue($decision->viaDefault());
        $this->assertSame(AccessRule::ACTION_ALLOW, app(AccessRuleService::class)->defaultAction());
    }

    public function test_evaluator_takes_the_lowest_priority_number_first(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');

        $this->rule(['name' => 'allows alice late', 'action' => AccessRule::ACTION_ALLOW, 'priority' => 20, 'subject_user_id' => $alice->id]);
        $deny = $this->rule(['name' => 'denies alice first', 'action' => AccessRule::ACTION_DENY, 'priority' => 10, 'subject_user_id' => $alice->id]);

        $decision = app(AccessRuleService::class)->evaluate($alice, $target);

        $this->assertFalse($decision->allowed);
        $this->assertSame($deny->id, $decision->matchedRule?->id);
    }

    public function test_equal_priorities_fall_back_to_the_oldest_rule(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');

        $first = $this->rule(['name' => 'first deny', 'priority' => 50, 'subject_user_id' => $alice->id]);
        $this->rule(['name' => 'second allow', 'action' => AccessRule::ACTION_ALLOW, 'priority' => 50, 'subject_user_id' => $alice->id]);

        $decision = app(AccessRuleService::class)->evaluate($alice, $target);

        $this->assertFalse($decision->allowed);
        $this->assertSame($first->id, $decision->matchedRule?->id);
    }

    public function test_disabled_rules_do_not_decide(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');

        $this->rule(['name' => 'disabled deny', 'priority' => 1, 'enabled' => false, 'subject_user_id' => $alice->id]);
        $allow = $this->rule(['name' => 'live allow', 'action' => AccessRule::ACTION_ALLOW, 'priority' => 10, 'subject_user_id' => $alice->id]);

        $decision = app(AccessRuleService::class)->evaluate($alice, $target);

        $this->assertTrue($decision->allowed);
        $this->assertSame($allow->id, $decision->matchedRule?->id);
    }

    public function test_group_subject_and_device_group_target_match_only_their_members(): void
    {
        $helpdesk = Group::create(['name' => 'Helpdesk', 'type' => Group::TYPE_DEFAULT]);
        $other = Group::create(['name' => 'Finance', 'type' => Group::TYPE_DEFAULT]);
        $deviceGroup = DeviceGroup::create(['name' => 'Reception']);

        $member = $this->user('helpdesk-member', $helpdesk->id);
        $outsider = $this->user('finance-member', $other->id);
        $inGroup = $this->device('reception-pc', null, $deviceGroup->id);
        $outside = $this->device('finance-pc');

        $rule = $this->rule([
            'name' => 'helpdesk reaches reception',
            'action' => AccessRule::ACTION_ALLOW,
            'subject_group_id' => $helpdesk->id,
            'target_device_group_id' => $deviceGroup->id,
        ]);

        $service = app(AccessRuleService::class);

        $this->assertSame($rule->id, $service->evaluate($member, $inGroup)->matchedRule?->id);
        $this->assertNull($service->evaluate($outsider, $inGroup)->matchedRule);
        $this->assertNull($service->evaluate($member, $outside)->matchedRule);
    }

    public function test_default_deny_still_allows_an_explicit_allow_rule(): void
    {
        $alice = $this->user('alice');
        $allowedTarget = $this->device('allowed-pc');
        $otherTarget = $this->device('other-pc');

        app(AccessRuleService::class)->setDefaultAction(AccessRule::ACTION_DENY);
        $this->rule([
            'name' => 'alice may use her own machine',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 5,
            'subject_user_id' => $alice->id,
            'target_device_id' => $allowedTarget->id,
        ]);

        $service = app(AccessRuleService::class);

        $this->assertTrue($service->evaluate($alice, $allowedTarget)->allowed);
        $this->assertFalse($service->evaluate($alice, $otherTarget)->allowed);
    }

    public function test_a_denied_session_is_queued_for_the_next_heartbeat_and_alarmed(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');
        // The controller's peer id belongs to a device alice owns, which is how the connecting
        // account is resolved from the audit payload.
        $this->device('controller-device', $alice->id);

        $rule = $this->rule([
            'name' => 'alice is blocked',
            'priority' => 1,
            'subject_user_id' => $alice->id,
            'target_device_id' => $target->id,
        ]);

        $this->reportSession($target);

        $this->assertSame([42], Cache::get('rd:disconnect:target-1'));
        $this->assertDatabaseHas('alarms', [
            'peer_id' => 'target-1',
            'type' => SessionAccessEnforcer::ALARM_TYPE,
        ]);
        $this->assertStringContainsString('alice is blocked', (string) Alarm::query()
            ->where('type', SessionAccessEnforcer::ALARM_TYPE)
            ->value('message'));
        $this->assertDatabaseHas('audit_conns', ['peer_id' => 'target-1', 'conn_id' => 42]);

        // The device learns about it on the next heartbeat, and only once.
        $this->postJson('/api/heartbeat', [
            'id' => 'target-1',
            'uuid' => 'uuid-target-1',
            'modified_at' => 0,
        ])->assertOk()->assertJson(['disconnect' => [42]]);

        $this->assertNull(Cache::get('rd:disconnect:target-1'));
        $this->assertSame($rule->id, AccessRule::query()->value('id'));
    }

    public function test_allowed_sessions_are_not_queued(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');
        $this->device('controller-device', $alice->id);

        $this->rule([
            'name' => 'alice may connect',
            'action' => AccessRule::ACTION_ALLOW,
            'subject_user_id' => $alice->id,
            'target_device_id' => $target->id,
        ]);

        $this->reportSession($target);

        $this->assertNull(Cache::get('rd:disconnect:target-1'));
        $this->assertDatabaseMissing('alarms', ['type' => SessionAccessEnforcer::ALARM_TYPE]);
    }

    public function test_a_session_from_an_unknown_controller_is_recorded_but_not_closed(): void
    {
        $target = $this->device('target-1');

        app(AccessRuleService::class)->setDefaultAction(AccessRule::ACTION_DENY);

        // No device owns "controller-device", so the connecting account cannot be resolved.
        $this->reportSession($target);

        $this->assertNull(Cache::get('rd:disconnect:target-1'));
        $this->assertDatabaseHas('audit_conns', ['peer_id' => 'target-1', 'conn_id' => 42]);
        $this->assertDatabaseMissing('alarms', ['type' => SessionAccessEnforcer::ALARM_TYPE]);
    }

    public function test_tester_returns_the_same_decision_enforcement_acts_on(): void
    {
        $admin = $this->admin();
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $laptop = $this->device('laptop-1', $alice->id);
        $server = $this->device('server-1', $bob->id);
        $this->device('controller-device', $alice->id);

        // Deny alice -> laptop, allow bob -> server, and leave everything else to the default.
        $this->rule([
            'name' => 'alice cannot use the laptop',
            'priority' => 10,
            'subject_user_id' => $alice->id,
            'target_device_id' => $laptop->id,
        ]);
        $this->rule([
            'name' => 'bob may use the server',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 20,
            'subject_user_id' => $bob->id,
            'target_device_id' => $server->id,
        ]);

        $service = app(AccessRuleService::class);

        $cases = [
            [$alice, $laptop, false],
            [$bob, $server, true],
            [$bob, $laptop, true],
        ];

        foreach ($cases as [$user, $device, $expected]) {
            $decision = $service->evaluate($user, $device);

            $this->actingAs($admin)
                ->postJson('/admin/access-rules/test', ['user_id' => $user->id, 'device_id' => $device->id])
                ->assertOk()
                ->assertJson([
                    'allowed' => $expected,
                    'rule' => $decision->matchedRule === null ? null : [
                        'id' => $decision->matchedRule->id,
                        'name' => $decision->matchedRule->name,
                    ],
                ]);
        }

        $this->reportSession($laptop);
        $this->assertSame([42], Cache::get('rd:disconnect:laptop-1'));

        $this->reportSession($server, ['conn_id' => 43, 'session_id' => 'session-43']);
        $this->assertNull(Cache::get('rd:disconnect:server-1'));
    }

    public function test_enforcement_decision_matches_the_evaluator(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');
        $this->device('controller-device', $alice->id);

        $rule = $this->rule(['name' => 'blocked', 'subject_user_id' => $alice->id]);

        $this->reportSession($target);

        $audit = AuditConn::query()->latest('id')->firstOrFail();
        $decision = app(AccessRuleService::class)->evaluate($alice, $target);
        $enforced = app(SessionAccessEnforcer::class)->resolveController($audit);

        $this->assertSame($alice->id, $enforced?->id);
        $this->assertSame($rule->id, $decision->matchedRule?->id);
        $this->assertFalse($decision->allowed);
    }

    public function test_tester_stays_inside_a_scoped_delegates_boundary(): void
    {
        $delegate = $this->delegate(['access_rules.view'], AdminRole::TYPE_INDIVIDUAL);
        $ownDevice = $this->device('delegate-pc', $delegate->id);
        $foreignDevice = $this->device('foreign-pc', $this->user('someone-else')->id);

        $this->actingAs($delegate)
            ->postJson('/admin/access-rules/test', ['user_id' => $delegate->id, 'device_id' => $ownDevice->id])
            ->assertOk();

        $this->actingAs($delegate)
            ->postJson('/admin/access-rules/test', ['user_id' => $delegate->id, 'device_id' => $foreignDevice->id])
            ->assertForbidden();

        $this->actingAs($delegate)
            ->postJson('/admin/access-rules/test', ['user_id' => $this->user('third-party')->id, 'device_id' => $ownDevice->id])
            ->assertForbidden();

        // An id that does not exist answers exactly like one that is merely out of scope.
        $this->actingAs($delegate)
            ->postJson('/admin/access-rules/test', ['user_id' => $delegate->id, 'device_id' => 999999])
            ->assertForbidden();
    }

    public function test_view_permission_grants_read_only_access(): void
    {
        $this->rule(['name' => 'visible', 'subject_user_id' => $this->user('alice')->id]);
        $delegate = $this->delegate(['access_rules.view']);

        $this->actingAs($delegate)->get('/admin/access-rules')->assertOk()->assertSee('visible');
        // A GET without the permission is a redirect with an error; a mutation is a hard 403.
        $this->actingAs($delegate)->get('/admin/access-rules/create')
            ->assertRedirect(route('admin.dashboard'));
        $this->actingAs($delegate)->post('/admin/access-rules', [
            'name' => 'sneaky',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 1,
        ])->assertForbidden();
        $this->actingAs($delegate)->put('/admin/access-rules/default-action', ['default_action' => 'deny'])->assertForbidden();
        $this->actingAs($delegate)->delete('/admin/access-rules/'.AccessRule::query()->value('id'))->assertForbidden();

        $this->assertSame(AccessRule::ACTION_ALLOW, app(AccessRuleService::class)->defaultAction());
        $this->assertDatabaseMissing('access_rules', ['name' => 'sneaky']);
    }

    public function test_edit_permission_alone_does_not_let_a_scoped_delegate_write(): void
    {
        $delegate = $this->delegate(['access_rules.view', 'access_rules.edit'], AdminRole::TYPE_INDIVIDUAL);
        $alice = $this->user('alice');

        $this->actingAs($delegate)->post('/admin/access-rules', [
            'name' => 'escalates alice',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 1,
            'subject_user_id' => $alice->id,
        ])->assertForbidden();

        $this->assertDatabaseCount('access_rules', 0);
    }

    public function test_missing_permission_sends_a_delegate_back_to_the_dashboard(): void
    {
        $delegate = $this->delegate(['devices.view']);

        $this->actingAs($delegate)
            ->get('/admin/access-rules')
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHasErrors('permission');

        $this->actingAs($delegate)
            ->get('/admin/control-roles')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_full_admin_creates_updates_and_deletes_a_rule(): void
    {
        $admin = $this->admin();
        $alice = $this->user('alice');
        $target = $this->device('target-1');

        $this->actingAs($admin)->post('/admin/access-rules', [
            'name' => 'alice may use target',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 7,
            'enabled' => '1',
            'subject_user_id' => $alice->id,
            'target_device_id' => $target->id,
            'note' => 'onboarding',
        ])->assertRedirect(route('admin.access-rules.index'));

        $rule = AccessRule::query()->firstOrFail();
        $this->assertSame(7, $rule->priority);
        $this->assertTrue($rule->enabled);
        $this->assertSame($alice->id, $rule->subject_user_id);

        $this->actingAs($admin)->put(route('admin.access-rules.update', $rule), [
            'name' => 'alice may use target (disabled)',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 8,
            'subject_user_id' => $alice->id,
            'target_device_id' => $target->id,
        ])->assertRedirect(route('admin.access-rules.index'));

        $rule->refresh();
        $this->assertSame(8, $rule->priority);
        $this->assertFalse($rule->enabled, 'An unchecked state box must disable the rule.');

        $this->actingAs($admin)->delete(route('admin.access-rules.destroy', $rule))
            ->assertRedirect(route('admin.access-rules.index'));
        $this->assertDatabaseCount('access_rules', 0);
    }

    public function test_a_rule_needs_exactly_one_subject_and_at_most_one_target(): void
    {
        $admin = $this->admin();
        $alice = $this->user('alice');
        $group = Group::create(['name' => 'Ops', 'type' => Group::TYPE_DEFAULT]);
        $first = $this->device('first-pc');
        $second = $this->device('second-pc');

        $this->actingAs($admin)->post('/admin/access-rules', [
            'name' => 'no subject',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 1,
        ])->assertSessionHasErrors('subject');

        $this->actingAs($admin)->post('/admin/access-rules', [
            'name' => 'two subjects',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 1,
            'subject_user_id' => $alice->id,
            'subject_group_id' => $group->id,
        ])->assertSessionHasErrors('subject');

        $this->actingAs($admin)->post('/admin/access-rules', [
            'name' => 'two targets',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 1,
            'subject_user_id' => $alice->id,
            'target_device_id' => $first->id,
            'target_device_group_id' => DeviceGroup::create(['name' => 'Site'])->id,
        ])->assertSessionHasErrors('target');

        $this->actingAs($admin)->post('/admin/access-rules', [
            'name' => 'missing subject row',
            'action' => AccessRule::ACTION_ALLOW,
            'priority' => 1,
            'subject_user_id' => 999999,
        ])->assertSessionHasErrors('subject_user_id');

        $this->assertDatabaseCount('access_rules', 0);
    }

    public function test_default_action_can_be_changed_by_a_full_admin(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put('/admin/access-rules/default-action', ['default_action' => AccessRule::ACTION_DENY])
            ->assertRedirect(route('admin.access-rules.index'));

        $this->assertSame(AccessRule::ACTION_DENY, app(AccessRuleService::class)->defaultAction());

        $this->actingAs($admin)
            ->put('/admin/access-rules/default-action', ['default_action' => 'banana'])
            ->assertSessionHasErrors('default_action');
    }

    public function test_control_roles_store_a_strict_permission_map(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/control-roles', [
            'name' => 'View only',
            'perms' => ['keyboard_mouse', 'clipboard'],
            'note' => 'read-along support',
        ])->assertRedirect(route('admin.control-roles.index'));

        $role = ControlRole::query()->firstOrFail();

        $this->assertTrue($role->allows('keyboard_mouse'));
        $this->assertTrue($role->allows('clipboard'));
        $this->assertFalse($role->allows('file_transfer'));
        $this->assertSame(['keyboard_mouse', 'clipboard'], $role->grantedCapabilities());
        $this->assertSame('N', $role->strategyOptions()['enable-file-transfer']);
        $this->assertSame('Y', $role->strategyOptions()['enable-clipboard']);
        $this->assertSame([
            'keyboard_mouse', 'clipboard', 'file_transfer', 'audio', 'terminal', 'tunnel', 'restart', 'recording',
        ], array_keys(ControlRole::OPTION_KEYS));

        // Renaming onto an existing name is refused, and a capability outside the catalogue too.
        $this->actingAs($admin)->post('/admin/control-roles', ['name' => 'View only'])
            ->assertSessionHasErrors('name');
        $this->actingAs($admin)->post('/admin/control-roles', ['name' => 'Escalate', 'perms' => ['root']])
            ->assertSessionHasErrors('perms.0');

        $this->actingAs($admin)->get('/admin/control-roles')->assertOk()->assertSee('View only')
            ->assertSee('Not enforced yet');
    }

    public function test_control_roles_are_not_yet_enforced(): void
    {
        // The honest status: a device policy is the only channel the client accepts today, and it
        // applies to every controller of the device, so nothing is pushed from a control role.
        $this->assertFalse(ControlRole::ENFORCED);
        $this->assertStringContainsString('Not enforced yet', ControlRole::enforcementNotice());
    }

    public function test_a_deny_rule_drops_its_control_role(): void
    {
        $admin = $this->admin();
        $role = ControlRole::create(['name' => 'Kiosk', 'perms' => ['keyboard_mouse' => true]]);

        $this->actingAs($admin)->post('/admin/access-rules', [
            'name' => 'deny with role',
            'action' => AccessRule::ACTION_DENY,
            'priority' => 1,
            'subject_user_id' => $this->user('alice')->id,
            'control_role_id' => $role->id,
        ])->assertRedirect();

        $this->assertNull(AccessRule::query()->value('control_role_id'));
    }

    public function test_deleting_a_control_role_keeps_the_rule(): void
    {
        $admin = $this->admin();
        $role = ControlRole::create(['name' => 'Kiosk', 'perms' => ['keyboard_mouse' => true]]);
        $rule = $this->rule([
            'name' => 'kiosk access',
            'action' => AccessRule::ACTION_ALLOW,
            'subject_user_id' => $this->user('alice')->id,
            'control_role_id' => $role->id,
        ]);

        $this->actingAs($admin)->delete(route('admin.control-roles.destroy', $role))
            ->assertRedirect(route('admin.control-roles.index'));

        $rule->refresh();
        $this->assertNull($rule->control_role_id);
        $this->assertDatabaseCount('access_rules', 1);
    }

    public function test_deleting_the_target_device_removes_the_rule(): void
    {
        $alice = $this->user('alice');
        $target = $this->device('target-1');
        $this->rule(['name' => 'scoped', 'subject_user_id' => $alice->id, 'target_device_id' => $target->id]);

        $target->delete();

        // A dangling device target must never degrade into "all devices".
        $this->assertDatabaseCount('access_rules', 0);
    }

    public function test_rule_and_control_role_pages_render_for_a_full_admin(): void
    {
        $admin = $this->admin();
        $rule = $this->rule(['name' => 'render check', 'subject_user_id' => $this->user('alice')->id]);
        $role = ControlRole::create(['name' => 'Render role', 'perms' => ['clipboard' => true]]);

        $this->actingAs($admin)->get('/admin/access-rules/create')
            ->assertOk()->assertSee('Create a connection rule');
        $this->actingAs($admin)->get(route('admin.access-rules.edit', $rule))
            ->assertOk()->assertSee('render check');
        $this->actingAs($admin)->get('/admin/control-roles/create')
            ->assertOk()->assertSee('Create a control role');
        $this->actingAs($admin)->get(route('admin.control-roles.edit', $role))
            ->assertOk()->assertSee('Render role');
    }

    public function test_menu_exposes_connection_rules_only_with_the_permission(): void
    {
        $this->assertContains(
            'admin.access-rules.index',
            array_merge(...array_map(
                static fn (array $group): array => array_column($group['items'], 'route'),
                AdminMenu::visibleFor($this->admin()),
            )),
        );

        $without = array_merge(...array_map(
            static fn (array $group): array => array_column($group['items'], 'route'),
            AdminMenu::visibleFor($this->delegate(['devices.view'])),
        ));
        $this->assertNotContains('admin.access-rules.index', $without);
    }
}
