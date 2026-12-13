<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Strategy;
use App\Models\User;
use App\Support\ClientOptionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The read-only "Available options" page (docs/modernization/18-client-option-apply-routes.md):
 * every catalog key is listed once, with the route that actually applies it, and no stored
 * strategy value — above all no secret — can reach it.
 */
class ClientConfigOptionsPageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'admin', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    /**
     * A delegated console user holding exactly the given permissions.
     *
     * @param  list<string>  $perms
     */
    private function delegate(array $perms): User
    {
        $role = AdminRole::create([
            'name' => 'Delegate',
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => $perms,
        ]);
        $user = User::create([
            'username' => 'delegate', 'password' => 'secret12345',
            'is_admin' => false, 'status' => User::STATUS_NORMAL,
        ]);
        $user->adminRoles()->attach($role);

        return $user;
    }

    /**
     * The rendered `<tr>` of one option, taken from its `data-key` up to the row's closing tag.
     */
    private function rowFor(string $html, string $key): string
    {
        $start = strpos($html, 'data-key="'.e($key).'"');
        $this->assertNotFalse($start, "The options page has no row for {$key}.");

        return substr($html, (int) $start, (int) strpos($html, '</tr>', (int) $start) - (int) $start);
    }

    public function test_a_holder_of_deploy_view_sees_the_page(): void
    {
        $this->actingAs($this->delegate(['deploy.view']))
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->assertSee('Available options')
            ->assertSee('Client options');
    }

    public function test_the_page_lists_every_catalog_key_once_in_tier_then_key_order(): void
    {
        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        foreach (array_keys(ClientOptionCatalog::all()) as $key) {
            $this->assertSame(
                1,
                substr_count($content, 'data-key="'.e($key).'"'),
                "The options page does not list the catalog key {$key} exactly once.",
            );
        }

        // Sorted by tier (the order the client reads its layers) and then by key: the first
        // settings key alphabetically, and the last of the `other` keys.
        $this->assertSame(
            array_key_first(ClientOptionCatalog::all()),
            'access-mode',
            'This assertion assumes the catalog still starts with access-mode.',
        );
        $firstRow = strpos($content, 'data-option-row');
        $this->assertStringContainsString('data-key="access-mode"', substr($content, (int) $firstRow, 400));
        $this->assertSame(1, preg_match_all('/data-key="reg_recovery"/', $content));
        $this->assertGreaterThan(strpos($content, 'data-key="hide-tray"'), strpos($content, 'data-key="reg_recovery"'));
    }

    public function test_a_deny_listed_key_is_marked_as_ignored_in_a_server_push(): void
    {
        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $denyListed = array_filter(
            ClientOptionCatalog::all(),
            static fn (array $option): bool => isset($option['deny_listed_since']),
        );

        $this->assertNotSame([], $denyListed);
        $this->assertSame(
            count($denyListed),
            substr_count($content, 'Ignored in server pushes since 1.5.3'),
            'Every deny-listed key — and only those — carries the ignored-in-pushes badge.',
        );

        $row = $this->rowFor($content, 'enable-trusted-devices');
        $this->assertStringContainsString('Ignored in server pushes since 1.5.3', $row);
        $this->assertStringContainsString('--option', $row);
        $this->assertStringNotContainsString('Strategy', $row);
    }

    public function test_a_builtin_key_says_a_custom_built_client_is_the_only_route(): void
    {
        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $row = $this->rowFor($content, 'hide-tray');
        $this->assertStringContainsString('Custom-built client only', $row);
        $this->assertStringNotContainsString('Strategy', $row);

        // `--option` writes Config2.options, which the builtin layer never reads (doc 18 §2).
        $this->assertStringNotContainsString('--option', $row);
    }

    public function test_a_settings_key_lists_both_a_strategy_and_the_command_line(): void
    {
        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $row = $this->rowFor($content, 'enable-keyboard');
        $this->assertStringContainsString('Strategy', $row);
        $this->assertStringContainsString('--option', $row);
        $this->assertStringNotContainsString('Custom-built client only', $row);
    }

    /**
     * The same "RustDesk X+" badge the Strategy editor shows, for the same keys: one helper
     * (ClientOptionCatalog::needsNewerThanFloor) decides, so the two pages cannot disagree.
     */
    public function test_a_setting_that_needs_a_newer_client_carries_the_same_badge(): void
    {
        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('RustDesk 1.5.4+', $this->rowFor($content, 'api-idle-heartbeat-interval-seconds'));
        $this->assertStringContainsString('RustDesk 1.5.4+', $this->rowFor($content, 'allow-drm-capture'));

        // A key the oldest supported client already reads says nothing, and its Notices cell keeps
        // the em dash instead of going blank.
        $keyboardRow = $this->rowFor($content, 'enable-keyboard');
        $this->assertStringNotContainsString('rd-badge--info', $keyboardRow);
        $this->assertStringContainsString('—', $keyboardRow);

        // Every badge is the one the catalog implies — no key above the floor is left unlabelled.
        $expected = 0;
        foreach (array_keys(ClientOptionCatalog::all()) as $key) {
            if (ClientOptionCatalog::needsNewerThanFloor($key) !== null) {
                $expected++;
            }
        }
        $this->assertGreaterThan(0, $expected);
        $this->assertSame($expected, substr_count($content, 'rd-badge rd-badge--info" title="This setting needs RustDesk'));
    }

    public function test_a_sensitive_key_carries_the_secret_value_badge(): void
    {
        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk()
            ->getContent();

        $sensitive = array_filter(
            ClientOptionCatalog::all(),
            static fn (array $option): bool => (bool) ($option['sensitive'] ?? false),
        );

        $this->assertNotSame([], $sensitive);
        $this->assertSame(count($sensitive), substr_count($content, 'Secret value'));
        $this->assertStringContainsString('Secret value', $this->rowFor($content, 'proxy-password'));
        $this->assertStringNotContainsString('Secret value', $this->rowFor($content, 'proxy-url'));
    }

    public function test_the_page_never_renders_a_stored_strategy_value(): void
    {
        $strategy = Strategy::create([
            'name' => 'Proxy policy',
            'enabled' => true,
            'modified_at' => 1,
            'options' => [
                'proxy-password' => 'stored-proxy-secret-value',
                'proxy-url' => 'socks5://10.11.12.13:1080',
            ],
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('admin.client-config.options'))
            ->assertOk();

        $response
            ->assertDontSee('stored-proxy-secret-value')
            ->assertDontSee('socks5://10.11.12.13:1080')
            // The key is listed, so this is about the value and not a missing row.
            ->assertSee('proxy-password');

        $this->assertNotNull($strategy->fresh());
    }

    public function test_a_user_without_deploy_view_is_sent_away(): void
    {
        $this->actingAs($this->delegate(['devices.view']))
            ->get(route('admin.client-config.options'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_a_guest_is_redirected_to_the_console_login(): void
    {
        $this->get(route('admin.client-config.options'))->assertRedirect('/admin/login');
    }

    public function test_the_route_is_a_read_only_get_behind_deploy_view(): void
    {
        $route = Route::getRoutes()->getByName('admin.client-config.options');

        $this->assertNotNull($route);
        $this->assertSame(url('/admin/client-config/options'), route('admin.client-config.options'));
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('permission:deploy.view', $route->gatherMiddleware());
    }

    public function test_get_filter_parameters_only_preselect_the_controls(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.client-config.options', [
            'q' => 'proxy',
            'tier' => 'settings',
            'route' => 'strategy',
            'deny' => '1',
        ]))->assertOk();

        $content = (string) $response->getContent();

        $response
            ->assertSee('value="proxy"', false)
            ->assertSee('value="settings" selected', false)
            ->assertSee('value="strategy" selected', false)
            ->assertSee('id="optionDeny" checked', false);

        // Only preselecting: every row is still rendered, filtered or not.
        $this->assertSame(
            1,
            substr_count($content, 'data-key="proxy-password"'),
        );
    }

    public function test_unknown_filter_values_are_ignored(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.client-config.options', [
            'tier' => 'not-a-tier',
            'route' => 'not-a-route',
            'deny' => 'not-a-boolean',
        ]))->assertOk();

        $response
            ->assertDontSee('not-a-tier')
            ->assertDontSee('not-a-route');

        $content = (string) $response->getContent();

        // The compare step's file select has its own default, so check the tier filter itself:
        // an unknown ?tier= must leave every option of it unselected.
        $this->assertSame(1, preg_match('/<select[^>]*id="optionTier".*?<\/select>/s', $content, $tierFilter));
        $this->assertStringNotContainsString('selected', $tierFilter[0]);
        $this->assertStringNotContainsString('id="optionDeny" checked', $content);
    }
}
