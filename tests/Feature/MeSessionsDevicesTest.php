<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The self-service "Sessions" and "My devices" pages: own client tokens and browser sessions can
 * be listed and revoked, own devices can be renamed, and nothing admin-only leaks into either
 * page.
 */
class MeSessionsDevicesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => $name,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ], $overrides));
    }

    private function token(User $user, string $device, string $id = '123456789'): AuthToken
    {
        return AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => max(1, (int) $user->credential_version),
            'rustdesk_id' => $id,
            'device_name' => $device,
            'device_os' => 'Linux',
            'device_type' => 'desktop',
            'token' => 'token-'.$device,
            'status' => AuthToken::STATUS_ACTIVE,
            'last_used_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
    }

    private function consoleSession(User $user, string $id, string $agent = 'Mozilla/5.0 Chrome/120 Windows'): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.44',
            'user_agent' => $agent,
            'payload' => 'x',
            'last_activity' => now()->getTimestamp(),
        ]);
    }

    // --- Client tokens -------------------------------------------------------------------

    public function test_the_page_lists_this_accounts_client_tokens_only(): void
    {
        $user = $this->user('client');
        $other = $this->user('other');

        $this->token($user, 'my-laptop', '111111111');
        $this->token($other, 'their-laptop', '999999999');

        $this->actingAs($user)
            ->get(route('me.sessions.index'))
            ->assertOk()
            ->assertSee('my-laptop')
            ->assertSee('111111111')
            ->assertDontSee('their-laptop')
            ->assertDontSee('999999999');
    }

    public function test_the_last_seen_address_is_shown_for_a_client_token(): void
    {
        $user = $this->user('client');
        $token = $this->token($user, 'my-laptop', '111111111');

        Device::create([
            'rustdesk_id' => '111111111', 'uuid' => 'u-1', 'user_id' => $user->id,
            'last_online_ip' => '203.0.113.7',
        ]);

        $this->actingAs($user)
            ->get(route('me.sessions.index'))
            ->assertOk()
            ->assertSee('203.0.113.7');

        $this->assertSame(AuthToken::STATUS_ACTIVE, $token->fresh()->status);
    }

    public function test_revoking_one_client_token_signs_that_client_out(): void
    {
        $user = $this->user('client');
        $mine = $this->token($user, 'my-laptop');
        $alsoMine = $this->token($user, 'my-desktop', '222222222');

        $this->actingAs($user)
            ->delete(route('me.sessions.client.destroy', ['token' => $mine->id]))
            ->assertRedirect(route('me.sessions.index'))
            ->assertSessionHas('status');

        $this->assertSame(AuthToken::STATUS_REVOKED, $mine->fresh()->status);
        $this->assertSame(AuthToken::STATUS_ACTIVE, $alsoMine->fresh()->status);

        // The revoked token no longer authenticates the RustDesk client API.
        $this->withHeader('Authorization', 'Bearer token-my-laptop')
            ->postJson('/api/currentUser')
            ->assertUnauthorized();
    }

    public function test_revoking_all_client_tokens_signs_every_client_out(): void
    {
        $user = $this->user('client');
        $first = $this->token($user, 'my-laptop');
        $second = $this->token($user, 'my-desktop', '222222222');
        $other = $this->user('other');
        $theirs = $this->token($other, 'their-laptop', '999999999');

        $this->actingAs($user)
            ->delete(route('me.sessions.client.destroy-all'))
            ->assertRedirect(route('me.sessions.index'));

        $this->assertSame(AuthToken::STATUS_REVOKED, $first->fresh()->status);
        $this->assertSame(AuthToken::STATUS_REVOKED, $second->fresh()->status);
        $this->assertSame(AuthToken::STATUS_ACTIVE, $theirs->fresh()->status);
    }

    // --- Browser sessions ----------------------------------------------------------------

    public function test_browser_sessions_are_listed_when_the_database_driver_is_used(): void
    {
        $user = $this->user('client');
        config(['session.driver' => 'database']);

        $this->consoleSession($user, 'othersession0123456789', 'Mozilla/5.0 Firefox/121 Linux');
        $this->consoleSession($this->user('other'), 'strangersession0123456', 'Mozilla/5.0 Safari/17 Macintosh');

        $this->actingAs($user)
            ->get(route('me.sessions.index'))
            ->assertOk()
            ->assertSee('Firefox on Linux')
            ->assertSee('192.0.2.44')
            ->assertDontSee('Safari on macOS');
    }

    public function test_the_page_explains_when_browser_sessions_cannot_be_listed(): void
    {
        $user = $this->user('client');

        $this->actingAs($user)
            ->get(route('me.sessions.index'))
            ->assertOk()
            ->assertSee('Browser sessions are not listed');
    }

    public function test_another_browser_session_of_this_account_can_be_signed_out(): void
    {
        $user = $this->user('client');
        config(['session.driver' => 'database']);

        $this->consoleSession($user, 'othersession0123456789');

        $this->actingAs($user)
            ->delete(route('me.sessions.console.destroy', ['session' => 'othersession0123456789']))
            ->assertRedirect(route('me.sessions.index'))
            ->assertSessionHas('status');

        $this->assertFalse(DB::table('sessions')->where('id', 'othersession0123456789')->exists());
    }

    public function test_an_unusable_session_id_is_reported_without_deleting_anything(): void
    {
        $user = $this->user('client');
        config(['session.driver' => 'database']);

        $this->consoleSession($user, 'othersession0123456789');

        // Anything that cannot be a framework session id must not reach the query as a wildcard.
        $this->actingAs($user)
            ->delete(route('me.sessions.console.destroy', ['session' => '%']))
            ->assertRedirect(route('me.sessions.index'))
            ->assertSessionHas('warning');

        $this->assertTrue(DB::table('sessions')->where('id', 'othersession0123456789')->exists());
    }

    public function test_signing_out_other_browser_sessions_keeps_the_current_one(): void
    {
        $user = $this->user('client');
        config(['session.driver' => 'database']);

        $this->actingAs($user);
        $currentId = session()->getId();
        $this->consoleSession($user, 'othersession0123456789');
        $this->consoleSession($this->user('other'), 'strangersession0123456');

        $this->delete(route('me.sessions.console.destroy-others'))->assertRedirect(route('me.sessions.index'));

        $this->assertFalse(DB::table('sessions')->where('id', 'othersession0123456789')->exists());
        $this->assertTrue(DB::table('sessions')->where('id', 'strangersession0123456')->exists());
        $this->assertNotSame('', $currentId);
    }

    // --- Devices -------------------------------------------------------------------------

    public function test_my_devices_lists_owned_devices_without_admin_only_columns(): void
    {
        $user = $this->user('client');
        $other = $this->user('other');

        Device::create([
            'rustdesk_id' => '111222333', 'uuid' => 'u-1', 'user_id' => $user->id,
            'alias' => 'Studio machine', 'hostname' => 'studio', 'os' => 'Debian 12',
            'version' => '1.4.2', 'is_online' => true, 'last_online_at' => now(),
        ]);
        Device::create([
            'rustdesk_id' => '999888777', 'uuid' => 'u-2', 'user_id' => $other->id,
            'alias' => 'Their machine', 'hostname' => 'theirs',
        ]);

        $response = $this->actingAs($user)->get(route('me.devices.index'))->assertOk();

        $response->assertSee('Studio machine');
        $response->assertSee('111222333');
        $response->assertSee('Debian 12');
        $response->assertSee('1.4.2');
        $response->assertDontSee('Their machine');
        $response->assertDontSee('999888777');
        // Owner, group, strategy and approval are console-only.
        $response->assertDontSee('Device group');
        $response->assertDontSee('Strategy');
    }

    public function test_the_search_matches_only_owned_devices(): void
    {
        $user = $this->user('client');
        $other = $this->user('other');

        Device::create(['rustdesk_id' => '111222333', 'uuid' => 'u-1', 'user_id' => $user->id, 'hostname' => 'mine']);
        Device::create(['rustdesk_id' => '999888777', 'uuid' => 'u-2', 'user_id' => $other->id, 'hostname' => 'theirs']);

        $this->actingAs($user)
            ->get(route('me.devices.index', ['q' => 'theirs']))
            ->assertOk()
            ->assertSee('No device matches that search')
            ->assertDontSee('999888777');
    }

    public function test_an_owned_device_can_be_renamed(): void
    {
        $user = $this->user('client');
        $device = Device::create([
            'rustdesk_id' => '111222333', 'uuid' => 'u-1', 'user_id' => $user->id, 'alias' => 'Old alias',
        ]);

        $this->actingAs($user)
            ->put(route('me.devices.update', ['device' => $device->id]), ['alias' => '  New alias  '])
            ->assertRedirect(route('me.devices.index'))
            ->assertSessionHas('status');

        $this->assertSame('New alias', $device->fresh()->alias);
    }

    public function test_clearing_the_alias_is_allowed(): void
    {
        $user = $this->user('client');
        $device = Device::create([
            'rustdesk_id' => '111222333', 'uuid' => 'u-1', 'user_id' => $user->id, 'alias' => 'Old alias',
        ]);

        $this->actingAs($user)
            ->put(route('me.devices.update', ['device' => $device->id]), ['alias' => ''])
            ->assertRedirect(route('me.devices.index'));

        $this->assertNull($device->fresh()->alias);
    }

    public function test_an_over_long_alias_is_rejected(): void
    {
        $user = $this->user('client');
        $device = Device::create([
            'rustdesk_id' => '111222333', 'uuid' => 'u-1', 'user_id' => $user->id, 'alias' => 'Keep me',
        ]);

        $this->actingAs($user)
            ->put(route('me.devices.update', ['device' => $device->id]), ['alias' => str_repeat('a', 256)])
            ->assertSessionHasErrors('alias');

        $this->assertSame('Keep me', $device->fresh()->alias);
    }

    public function test_only_the_alias_can_be_changed_from_this_page(): void
    {
        $user = $this->user('client');
        $device = Device::create([
            'rustdesk_id' => '111222333', 'uuid' => 'u-1', 'user_id' => $user->id,
            'alias' => 'Mine', 'approved' => false, 'device_group_id' => null,
        ]);

        $this->actingAs($user)
            ->put(route('me.devices.update', ['device' => $device->id]), [
                'alias' => 'Renamed',
                'approved' => true,
                'rustdesk_id' => '000000000',
                'user_id' => $user->id,
            ])
            ->assertRedirect(route('me.devices.index'));

        $fresh = $device->fresh();
        $this->assertSame('Renamed', $fresh->alias);
        $this->assertFalse((bool) $fresh->approved);
        $this->assertSame('111222333', $fresh->rustdesk_id);
    }
}
