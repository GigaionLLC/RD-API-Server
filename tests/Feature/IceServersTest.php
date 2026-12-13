<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Device;
use App\Models\Strategy;
use App\Models\User;
use App\Support\IceServers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The `ice-servers` policy value.
 *
 * The client parses this value itself and refuses entries it cannot use — including a TURN server
 * without credentials, which fails *every* peer connection rather than just relayed ones. So the
 * console refuses a changed value it knows the client cannot read, offers the presets, and can
 * probe the STUN servers it already stores.
 */
class IceServersTest extends TestCase
{
    use RefreshDatabase;

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= tap(User::create([
            'username' => 'ice-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]), static function (User $user): void {
            $user->is_admin = true;
            $user->save();
        });
    }

    private function strategy(array $options = []): Strategy
    {
        return Strategy::create([
            'name' => 'ICE policy', 'enabled' => true, 'options' => $options, 'modified_at' => time(),
        ]);
    }

    public function test_a_valid_list_is_saved(): void
    {
        $strategy = $this->strategy();

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'ICE policy',
                'enabled' => 1,
                'opt' => ['ice-servers' => 'stun:stun.example.com:3478,turn://user:pass@turn.example.com:3478'],
            ])
            ->assertOk();

        $this->assertSame(
            'stun:stun.example.com:3478,turn://user:pass@turn.example.com:3478',
            $strategy->fresh()->options['ice-servers'],
        );
    }

    public function test_an_unknown_scheme_is_refused(): void
    {
        $strategy = $this->strategy();

        $response = $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'ICE policy',
                'enabled' => 1,
                'opt' => ['ice-servers' => 'http://stun.example.com'],
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('ICE servers', (string) $response->json('message'));
        $this->assertArrayNotHasKey('ice-servers', (array) $strategy->fresh()->options);
    }

    public function test_a_turn_server_without_credentials_is_refused(): void
    {
        $strategy = $this->strategy();

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'ICE policy',
                'enabled' => 1,
                'opt' => ['ice-servers' => 'turn:turn.example.com:3478'],
            ])
            ->assertStatus(422);
    }

    public function test_a_stored_value_that_was_not_edited_does_not_block_an_unrelated_save(): void
    {
        // A value stored by an older build, or by hand. It stays exactly as it is; the server
        // never rewrites or drops an administrator's value, and an unrelated save must work.
        $strategy = $this->strategy(['ice-servers' => 'turn:turn.example.com:3478', 'enable-clipboard' => 'N']);

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'ICE policy, renamed',
                'enabled' => 1,
                'opt' => ['ice-servers' => 'turn:turn.example.com:3478', 'enable-clipboard' => 'Y'],
            ])
            ->assertOk();

        $options = $strategy->fresh()->options;
        $this->assertSame('turn:turn.example.com:3478', $options['ice-servers']);
        $this->assertSame('Y', $options['enable-clipboard']);
    }

    public function test_the_editor_offers_the_presets_and_the_probe(): void
    {
        $strategy = $this->strategy(['ice-servers' => 'stun:stun.example.com:3478']);

        $html = $this->actingAs($this->admin())
            ->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('ice-servers', $html);
        $this->assertStringContainsString('Client default (built-in public STUN)', $html);
        $this->assertStringContainsString('Public STUN (Cloudflare + Google)', $html);
        $this->assertStringContainsString('Custom TURN server', $html);
        $this->assertStringContainsString('Test STUN', $html);
        $this->assertStringContainsString(IceServers::PUBLIC_STUN, $html);
        // The preset writes the same list the constant holds, so a preset and the client agree.
        $this->assertSame(IceServers::PUBLIC_STUN, IceServers::presetValue(IceServers::PRESET_PUBLIC_STUN));
    }

    public function test_the_probe_only_reaches_the_hosts_the_strategy_stores(): void
    {
        $strategy = $this->strategy(['ice-servers' => 'stun:127.0.0.1:9']);

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.strategies.ice-probe', $strategy), [
                // A hostile or curious caller cannot ask for another host: the body is ignored.
                'host' => '169.254.169.254',
                'port' => 80,
            ])
            ->assertOk();

        $results = (array) $response->json('results');
        $this->assertCount(1, $results);
        $this->assertSame('127.0.0.1', $results[0]['host']);
        $this->assertSame(9, $results[0]['port']);
        $this->assertSame('unreachable', $results[0]['status']);
    }

    public function test_the_probe_explains_when_no_stun_server_is_configured(): void
    {
        $strategy = $this->strategy(['ice-servers' => 'turn://user:pass@turn.example.com:3478']);

        $response = $this->actingAs($this->admin())
            ->postJson(route('admin.strategies.ice-probe', $strategy))
            ->assertOk();

        $this->assertSame([], $response->json('results'));
        $this->assertStringContainsString('No STUN server', (string) $response->json('message'));
    }

    public function test_the_probe_requires_the_permission_to_edit_the_policy(): void
    {
        $strategy = $this->strategy(['ice-servers' => 'stun:127.0.0.1:9']);
        $role = AdminRole::create([
            'name' => 'Policy viewer', 'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [], 'perms' => ['strategies.view'],
        ]);
        $delegate = User::create([
            'username' => 'ice-viewer', 'password' => 'secret12345', 'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);
        $delegate->adminRoles()->attach($role);

        $this->actingAs($delegate)
            ->postJson(route('admin.strategies.ice-probe', $strategy))
            ->assertForbidden();
    }

    public function test_the_probe_is_rate_limited(): void
    {
        $strategy = $this->strategy();

        // No STUN entry, so each call answers immediately without touching the network.
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($this->admin())
                ->postJson(route('admin.strategies.ice-probe', $strategy))
                ->assertOk();
        }

        $this->actingAs($this->admin())
            ->postJson(route('admin.strategies.ice-probe', $strategy))
            ->assertStatus(429);
    }

    public function test_a_deny_listed_key_says_how_many_devices_ignore_it(): void
    {
        Device::create(['rustdesk_id' => '100000001', 'uuid' => 'u1', 'version' => '1.4.9']);
        Device::create(['rustdesk_id' => '100000002', 'uuid' => 'u2', 'version' => '1.5.3']);
        Device::create(['rustdesk_id' => '100000003', 'uuid' => 'u3', 'version' => 'nightly']);

        $strategy = $this->strategy();

        $html = $this->actingAs($this->admin())
            ->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Ignored in pushes since 1.5.3', $html);
        $this->assertStringContainsString('1 of 3', $html);
        $this->assertStringContainsString('devices report RustDesk 1.5.3 or newer', $html);
    }

    public function test_the_impact_count_says_when_no_device_is_affected(): void
    {
        Device::create(['rustdesk_id' => '100000001', 'uuid' => 'u1', 'version' => '1.4.9']);

        $strategy = $this->strategy();

        $html = $this->actingAs($this->admin())
            ->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('No device reports RustDesk 1.5.3 or newer', $html);
    }
}
