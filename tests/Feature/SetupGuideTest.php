<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Services\SetupGuide;
use App\Services\TwoFactorService;
use App\Support\ClientVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The setup guide: a read-only checklist whose state always comes from the database or the
 * environment, filtered by what the signed-in operator may open.
 */
class SetupGuideTest extends TestCase
{
    use RefreshDatabase;

    /** The base64 public half of an Ed25519 key pair (hbbs writes this to id_ed25519.pub). */
    private const PUBLIC_KEY = 'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE=';

    private function admin(bool $withTwoFactor = false): User
    {
        return User::create([
            'username' => 'setup-admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
            'login_verify' => $withTwoFactor ? User::LOGIN_VERIFY_TOTP : User::LOGIN_VERIFY_OFF,
            'two_factor_enabled' => $withTwoFactor,
            'two_factor_secret' => $withTwoFactor ? app(TwoFactorService::class)->generateSecret() : null,
            'two_factor_confirmed_at' => $withTwoFactor ? now() : null,
        ]);
    }

    /** @param list<string> $permissions */
    private function delegate(array $permissions): User
    {
        $role = AdminRole::create([
            'name' => 'Setup delegate',
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => $permissions,
        ]);

        $user = User::create([
            'username' => 'setup-delegate',
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);
        $user->adminRoles()->attach($role);

        return $user;
    }

    /** Empty server endpoints and no key — the state a fresh deployment starts in. */
    private function forgetServerConfiguration(): void
    {
        config()->set('rustdesk.id_server', '');
        config()->set('rustdesk.relay_server', '');
        config()->set('rustdesk.api_server', '');
        config()->set('rustdesk.key', '');
        config()->set('rustdesk.key_file', '');
    }

    private function configureServer(): void
    {
        config()->set('rustdesk.id_server', 'rustdesk.example.com:21116');
        config()->set('rustdesk.relay_server', 'rustdesk.example.com:21117');
        config()->set('rustdesk.api_server', 'https://api.example.com');
        config()->set('rustdesk.key', self::PUBLIC_KEY);
        config()->set('rustdesk.key_file', '');
    }

    private function completeRequiredSetup(User $admin): void
    {
        $this->configureServer();

        $admin->forceFill([
            'login_verify' => User::LOGIN_VERIFY_TOTP,
            'two_factor_enabled' => true,
            'two_factor_secret' => app(TwoFactorService::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ])->save();

        Device::create([
            'rustdesk_id' => 'setup-device',
            'uuid' => 'setup-device-uuid',
            'approved' => true,
            // A device on the supported floor, so the "Clients are X or newer" step is satisfied.
            'version' => ClientVersion::floor(),
        ]);

        DeviceGroup::create(['name' => 'Workstations', 'is_default' => true]);
        Strategy::create(['name' => 'Baseline', 'enabled' => true, 'is_default' => true, 'options' => []]);
    }

    public function test_a_fresh_installation_shows_every_required_step_undone(): void
    {
        $this->forgetServerConfiguration();

        $response = $this->actingAs($this->admin())->get(route('admin.setup'));

        $response->assertOk()
            ->assertSee('Setup guide')
            ->assertSee('0 of 6 required steps done')
            ->assertSee('ID server: not set')
            ->assertSee('public key: not set')
            ->assertSee('API server: not set')
            ->assertSee('Your account still signs in with a password only.')
            ->assertSee('No device has contacted this server yet.')
            ->assertSee('No device group is marked as the default.')
            ->assertSee('No strategy is marked as the default.');

        // Every step is a link to the page where it is done, never a form, and it names that
        // page the way the sidebar does.
        $response->assertSee('Open Install & connect')
            ->assertSee('Open two-factor settings')
            ->assertSee('Open Device groups')
            ->assertSee('Open Device policies')
            ->assertSee('Open Client settings builder');

        // Nothing on this page writes: no form targets the settings endpoint (the sidebar links to
        // that page, which is a link, not a submission).
        $response->assertDontSee('action="'.route('admin.settings.update').'"', false);
    }

    public function test_finishing_the_required_steps_marks_them_done_and_counts_progress(): void
    {
        $admin = $this->admin();
        $this->completeRequiredSetup($admin);

        // One more device group + strategy to prove the queries read the flags, not the rows.
        DeviceGroup::create(['name' => 'Servers']);

        $this->actingAs($admin)->get(route('admin.setup'))
            ->assertOk()
            ->assertSee('6 of 6 required steps done')
            ->assertSee('Two-factor sign-in is active for your account.')
            ->assertSee('Devices have contacted this server.')
            ->assertSee('New devices join the default group automatically.')
            ->assertDontSee('0 of 6 required steps done');
    }

    public function test_the_optional_steps_report_their_own_state_without_counting_against_progress(): void
    {
        $admin = $this->admin();
        $this->completeRequiredSetup($admin);

        $this->actingAs($admin)->get(route('admin.setup'))
            ->assertSee('Only the default strategy applies so far.')
            ->assertSee('Every address book is private to its owner so far.')
            ->assertSee('6 of 6 required steps done');

        $strategy = Strategy::query()->firstOrFail();
        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE,
            'target_id' => 1,
        ]);

        $this->actingAs($admin)->get(route('admin.setup'))
            ->assertSee('At least one strategy is assigned to a group, user or device.')
            ->assertSee('6 of 6 required steps done');
    }

    public function test_a_disabled_default_strategy_is_reported_as_not_applied(): void
    {
        $admin = $this->admin();
        $this->completeRequiredSetup($admin);

        Strategy::query()->update(['enabled' => false]);

        $this->actingAs($admin)->get(route('admin.setup'))
            ->assertOk()
            ->assertSee('The default strategy is disabled, so its settings are not pushed.')
            ->assertSee('5 of 6 required steps done');
    }

    public function test_the_service_builds_the_same_list_for_the_page_and_the_dashboard(): void
    {
        $guide = app(SetupGuide::class);
        $admin = $this->admin();

        $steps = $guide->steps($admin);
        $summary = $guide->summary($admin);

        $this->assertCount(11, $steps);
        $this->assertSame(['server', 'two_factor', 'clients', 'client_version', 'device_group', 'strategy'], array_column(
            array_slice($steps, 0, 6),
            'key',
        ));
        $this->assertSame(6, $summary['total']);
        $this->assertSame(6, $summary['remaining']);
        $this->assertSame(
            count(array_filter($steps, static fn (array $step): bool => $step['required'])),
            $summary['total'],
        );
    }

    public function test_a_step_whose_target_page_the_user_cannot_view_is_omitted(): void
    {
        $this->forgetServerConfiguration();

        $delegate = $this->delegate(['dashboard.view', 'strategies.view']);

        $this->actingAs($delegate)->get(route('admin.setup'))
            ->assertOk()
            ->assertSee('Default strategy')
            ->assertSee('Open Device policies')
            ->assertDontSee('Default device group')
            ->assertDontSee('Open Device groups')
            ->assertDontSee('Open Install & connect')
            ->assertDontSee('Open Users')
            // Only the two required steps this user may open are counted.
            ->assertSee('0 of 2 required steps done');
    }

    public function test_the_route_is_a_read_only_get_behind_dashboard_view(): void
    {
        $route = Route::getRoutes()->getByName('admin.setup');

        $this->assertNotNull($route);
        $this->assertSame(url('/admin/setup'), route('admin.setup'));
        $this->assertSame(['GET', 'HEAD'], $route->methods());

        $middleware = $route->gatherMiddleware();
        $this->assertContains('web', $middleware);
        $this->assertContains('auth', $middleware);
        $this->assertContains('admin', $middleware);
        $this->assertContains('console.audit', $middleware);
        $this->assertContains('permission:dashboard.view', $middleware);
    }

    public function test_a_user_without_dashboard_view_is_sent_away(): void
    {
        $delegate = $this->delegate(['devices.view']);

        $this->actingAs($delegate)->get(route('admin.setup'))
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($delegate)
            ->withHeader('Accept', 'application/json')
            ->get(route('admin.setup'))
            ->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_the_console_login(): void
    {
        $this->get(route('admin.setup'))->assertRedirect('/admin/login');
    }

    public function test_the_sidebar_links_to_the_setup_guide(): void
    {
        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.setup'), false)
            ->assertSee('Setup guide');
    }

    public function test_a_delegate_without_dashboard_view_does_not_get_the_sidebar_entry(): void
    {
        $delegate = $this->delegate(['devices.view']);

        $this->actingAs($delegate)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertDontSee(route('admin.setup'), false);
    }

    public function test_the_dashboard_card_shows_while_a_required_step_is_open(): void
    {
        $admin = $this->admin();
        $this->forgetServerConfiguration();

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Finish setting up: 0 of 6 required steps done')
            ->assertSee('Open setup guide');

        $this->completeRequiredSetup($admin);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Finish setting up');
    }

    public function test_a_target_page_offers_a_way_back_only_when_asked(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.devices.index', ['from' => 'setup']))
            ->assertOk()
            ->assertSee('Back to setup guide')
            ->assertSee(route('admin.setup'), false);

        $this->actingAs($admin)->get(route('admin.devices.index'))
            ->assertOk()
            ->assertDontSee('Back to setup guide');

        // The query value is compared, never echoed.
        $this->actingAs($admin)->get(route('admin.devices.index', ['from' => '<script>alert(1)</script>']))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('Back to setup guide');
    }

    public function test_the_page_never_prints_the_server_key(): void
    {
        $admin = $this->admin();
        $this->completeRequiredSetup($admin);

        $content = (string) $this->actingAs($admin)->get(route('admin.setup'))->assertOk()->getContent();

        $this->assertStringContainsString('public key: set', $content);
        $this->assertStringNotContainsString(self::PUBLIC_KEY, $content);
    }
}
