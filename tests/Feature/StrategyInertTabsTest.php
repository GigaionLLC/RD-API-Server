<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Support\StrategyEditorTabs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Settings a strategy push can never reach get their own editor tabs ("Custom-built client" and
 * "Set on the device"), are kept in the strategy but left out of the heartbeat push, and can be
 * handed off: exported for a custom client build, or opened pre-selected in the client settings
 * builder.
 */
class StrategyInertTabsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'admin', 'password' => 'secret12345', 'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    /**
     * @return array<string, list<string>> tab key => option keys
     */
    private function arrangedKeys(): array
    {
        $byTab = [];
        foreach (StrategyEditorTabs::arrange((array) config('strategy_options.tabs')) as $tab) {
            foreach ($tab['sections'] as $section) {
                foreach ($section['options'] as $option) {
                    $byTab[$tab['key']][] = (string) $option['key'];
                }
            }
        }

        return $byTab;
    }

    public function test_options_are_regrouped_by_what_a_push_can_reach(): void
    {
        $byTab = $this->arrangedKeys();

        $this->assertContains('hide-tray', $byTab[StrategyEditorTabs::CUSTOM_CLIENT]);
        $this->assertContains('default-connect-password', $byTab[StrategyEditorTabs::CUSTOM_CLIENT]);
        $this->assertContains('enable-check-update', $byTab[StrategyEditorTabs::ON_DEVICE]);
        $this->assertContains('enable-file-copy-paste', $byTab[StrategyEditorTabs::ON_DEVICE]);

        // Pushable keys stay in their original tabs, and a deny-listed key (still applied by
        // clients older than 1.5.3) is not treated as inert.
        $this->assertContains('enable-keyboard', $byTab['security'] ?? []);
        $this->assertFalse(StrategyEditorTabs::isInert('enable-keyboard'));
        $this->assertFalse(StrategyEditorTabs::isInert('allow-websocket'));
        $this->assertFalse(StrategyEditorTabs::isInert('not-a-catalog-key'));

        // Every configured option is still offered exactly once.
        $configured = [];
        foreach (config('strategy_options.tabs') as $tab) {
            foreach ($tab['sections'] as $section) {
                foreach ($section['options'] as $option) {
                    $configured[] = (string) $option['key'];
                }
            }
        }
        $arranged = array_merge(...array_values($byTab));
        sort($configured);
        sort($arranged);
        $this->assertSame($configured, $arranged);

        // No pushable tab is left holding only inert keys.
        foreach ($byTab as $tabKey => $keys) {
            if (in_array($tabKey, [StrategyEditorTabs::CUSTOM_CLIENT, StrategyEditorTabs::ON_DEVICE], true)) {
                continue;
            }
            $this->assertNotSame([], array_filter($keys, fn (string $key): bool => ! StrategyEditorTabs::isInert($key)), $tabKey);
        }
    }

    public function test_the_editor_shows_both_tabs_with_their_explanations_and_hand_offs(): void
    {
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'options' => [], 'modified_at' => 1]);

        $this->actingAs($this->admin())->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->assertSee('Custom-built client')
            ->assertSee('Public RustDesk releases ignore them', false)
            ->assertSee(route('admin.strategies.custom-client-export', $strategy), false)
            ->assertSee('Set on the device')
            ->assertSee('Open in the Client settings builder')
            ->assertSee('include%5B0%5D=', false);
    }

    public function test_inert_settings_are_kept_but_never_pushed(): void
    {
        $device = Device::create(['rustdesk_id' => 'in-1', 'uuid' => 'in-u', 'approved' => true]);
        $strategy = Strategy::create([
            'name' => 'P', 'enabled' => true, 'modified_at' => 1,
            'options' => ['enable-keyboard' => 'N', 'hide-tray' => 'Y', 'enable-check-update' => 'N'],
        ]);
        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE,
            'target_id' => $device->id,
        ]);

        $response = $this->postJson('/api/heartbeat', ['id' => 'in-1', 'uuid' => 'in-u', 'modified_at' => 0])->assertOk();

        $response->assertJsonPath('strategy.config_options.enable-keyboard', 'N');
        $this->assertArrayNotHasKey('hide-tray', (array) $response->json('strategy.config_options'));
        $this->assertArrayNotHasKey('enable-check-update', (array) $response->json('strategy.config_options'));
        $this->assertSame('Y', $strategy->refresh()->options['hide-tray']);
    }

    public function test_the_custom_client_export_lists_built_in_values_and_withholds_secrets(): void
    {
        $strategy = Strategy::create([
            'name' => 'Kiosk', 'enabled' => true, 'modified_at' => 1,
            'options' => [
                'hide-tray' => 'Y',
                'default-connect-password' => 'do-not-export',
                'enable-keyboard' => 'N',
                'enable-check-update' => 'N',
            ],
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('admin.strategies.custom-client-export', $strategy))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=UTF-8');

        $this->assertStringContainsString('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('do-not-export', $response->getContent());

        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(['hide-tray' => 'Y'], $body['settings']);
        $this->assertSame(['default-connect-password'], $body['withheld_sensitive_keys']);
    }

    public function test_the_export_requires_a_signed_in_administrator(): void
    {
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'options' => ['hide-tray' => 'Y'], 'modified_at' => 1]);

        $this->get(route('admin.strategies.custom-client-export', $strategy))->assertRedirect();
    }

    public function test_the_builder_preselects_keys_from_the_link_but_never_values(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.client-config.options', ['include' => ['enable-check-update', 'not-a-key'], 'values' => ['enable-check-update' => 'N']]))
            ->assertOk()
            ->assertSee('value="enable-check-update" data-builder-include checked', false)
            ->assertDontSee('not-a-key');
    }
}
