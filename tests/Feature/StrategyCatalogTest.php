<?php

namespace Tests\Feature;

use App\Models\Strategy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The strategy option catalog (config/strategy_options.php) covers the documented
 * client policy keys (KEYS_SETTINGS / KEYS_BUILDIN_SETTINGS), and newly-added options
 * render in the editor and persist on save.
 */
class StrategyCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'admin', 'password' => 'secret12345', 'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    public function test_catalog_includes_the_newly_added_policy_keys(): void
    {
        $keys = [];
        foreach (config('strategy_options.tabs') as $tab) {
            foreach ($tab['sections'] as $section) {
                foreach ($section['options'] as $opt) {
                    $keys[] = $opt['key'];
                }
            }
        }

        foreach ([
            'disable-udp', 'allow-https-21114', 'use-raw-tcp-for-api',
            'proxy-url', 'proxy-username', 'proxy-password',
            'one-way-file-transfer', 'one-way-clipboard-redirection', 'file-transfer-max-files',
            'allow-insecure-tls-fallback', 'allow-hostname-as-id', 'register-device',
            'allow-deep-link-password', 'allow-deep-link-server-settings',
            'default-connect-password', 'disable-unlock-pin', 'remove-preset-password-warning',
            'enable-directx-capture', 'keep-awake-during-incoming-sessions',
            'enable-perm-change-in-accept-window',
            'main-window-always-on-top', 'allow-command-line-settings-when-settings-disabled',
            // 1.5.x client additions (verified at rustdesk a0c0963c, libs/base/src/config/keys.rs).
            'allow-drm-capture', 'id-whitelist', 'allow-kcp-congestion-control',
            // 1.5.4 (rustdesk 244a2dc3, #17256).
            'api-idle-heartbeat-interval-seconds',
        ] as $key) {
            $this->assertContains($key, $keys, "Catalog is missing {$key}");
        }
    }

    public function test_editor_renders_new_options_and_proxy_section(): void
    {
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'options' => [], 'modified_at' => 1]);

        $this->actingAs($this->admin())->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->assertSee('opt[proxy-url]')
            ->assertSee('opt[disable-udp]')
            ->assertSee('Proxy');
    }

    public function test_editor_badges_every_setting_whose_client_is_newer_than_the_floor(): void
    {
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'options' => [], 'modified_at' => 1]);

        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->getContent();

        // The two 1.5.4 settings: an administrator has to know that a 1.4.9 client ignores them.
        $this->assertStringContainsString('RustDesk 1.5.4+', $this->optionBlock($content, 'api-idle-heartbeat-interval-seconds'));
        $this->assertStringContainsString('RustDesk 1.5.4+', $this->optionBlock($content, 'allow-drm-capture'));

        // A setting the oldest supported client (docs/compatibility.md) already reads says nothing.
        $this->assertStringNotContainsString('rd-badge', $this->optionBlock($content, 'enable-keyboard'));

        // A settings key a 1.5.3+ client drops from a server push says so, and the full sentence
        // the old help line carried is still there — as the badge's tooltip and for screen readers.
        $block = $this->optionBlock($content, 'allow-websocket');
        $this->assertStringContainsString('Ignored in pushes since 1.5.3', $block);
        $this->assertStringContainsString('ignores this when pushed by a server; set it at install time with --option or the config string.', $block);

        // Every ignored-since option carries exactly one badge, and no other row does. Four keys
        // are in the client's 1.5.3 push filter: the two WebSocket ones, trusted devices and
        // the ICE server list.
        $this->assertSame(4, substr_count($content, 'Ignored in pushes since 1.5.3'));

        // The legend the option area opens with, read from the one floor constant.
        $this->assertStringContainsString(
            'Badges show the RustDesk version a setting needs, when newer than 1.4.9, and settings the client ignores when a server pushes them.',
            $content,
        );

        // The sentence is no longer a paragraph of its own: the badge carries it.
        $this->assertStringNotContainsString(
            'rd-strategy-section__help">RustDesk 1.5.3+ ignores this when pushed by a server',
            $content,
        );
    }

    public function test_editor_groups_options_a_strategy_push_cannot_apply_into_their_own_tabs(): void
    {
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'options' => [], 'modified_at' => 1]);

        $content = (string) $this->actingAs($this->admin())
            ->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->getContent();

        // Builtin keys live only in a custom-built client, local and display keys only in the
        // per-user settings files; neither list is KEYS_SETTINGS, so a strategy push cannot apply
        // them on any supported client (docs/modernization/18-client-option-apply-routes.md §4).
        // Since 1.10.0-beta.8 they sit in two tabs whose banner says so once, instead of a line on
        // every control.
        $customPane = $this->paneBlock($content, 'custom-client');
        $devicePane = $this->paneBlock($content, 'on-device');

        $this->assertStringContainsString('data-inert-tab="custom-client"', $customPane);
        $this->assertStringContainsString('for="strategy-opt-hide-tray"', $customPane);
        $this->assertStringContainsString('for="strategy-opt-file-transfer-max-files"', $customPane);
        $this->assertStringContainsString('Max files per transfer request', $customPane);

        $this->assertStringContainsString('data-inert-tab="on-device"', $devicePane);
        $this->assertStringContainsString('for="strategy-opt-enable-udp-punch"', $devicePane);
        $this->assertStringNotContainsString('for="strategy-opt-hide-tray"', $devicePane);

        // A settings key a strategy does push stays out of both.
        $this->assertStringNotContainsString('for="strategy-opt-enable-keyboard"', $customPane.$devicePane);

        // The whole inert set: 29 builtin + 6 local/display controls.
        $this->assertSame(29, substr_count($customPane, 'class="rd-strategy-option"'));
        $this->assertSame(6, substr_count($devicePane, 'class="rd-strategy-option"'));

        // The old per-control lines are gone.
        $this->assertStringNotContainsString('so pushing it in a strategy has no effect', $content);
    }

    /**
     * One tab pane of the editor, from its opening tag to the next pane.
     */
    private function paneBlock(string $html, string $pane): string
    {
        $start = strpos($html, 'id="strategy-pane-'.$pane.'"');
        $this->assertNotFalse($start, "pane {$pane} missing");
        $next = strpos($html, 'class="rd-strategy-pane', $start + 1);

        return substr($html, $start, $next === false ? null : $next - $start);
    }

    /**
     * One rendered option of the editor: from its label's `for` up to the next option's label.
     */
    private function optionBlock(string $html, string $key): string
    {
        $needle = 'for="strategy-opt-'.$key.'"';
        $start = strpos($html, $needle);
        $this->assertNotFalse($start, "The strategy editor does not render {$key}.");

        $next = strpos($html, 'for="strategy-opt-', (int) $start + strlen($needle));

        return substr($html, (int) $start, ($next === false ? strlen($html) : $next) - (int) $start);
    }

    public function test_new_options_persist_on_save(): void
    {
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'options' => [], 'modified_at' => 1]);

        $this->actingAs($this->admin())->put(route('admin.strategies.update', $strategy), [
            'name' => 'P', 'enabled' => 1,
            'opt' => [
                'disable-udp' => 'Y',
                'proxy-url' => 'socks5://10.0.0.1:1080',
                'one-way-file-transfer' => 'Y',
                'file-transfer-max-files' => '50',
            ],
        ])->assertOk();

        $strategy->refresh();
        $this->assertSame('Y', $strategy->options['disable-udp']);
        $this->assertSame('socks5://10.0.0.1:1080', $strategy->options['proxy-url']);
        $this->assertSame('Y', $strategy->options['one-way-file-transfer']);
        $this->assertSame('50', $strategy->options['file-transfer-max-files']);
    }
}
