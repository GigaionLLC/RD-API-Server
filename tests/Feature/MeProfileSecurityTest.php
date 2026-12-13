<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCredentialVersion;
use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserThird;
use App\Services\AccountCredentialService;
use App\Services\TwoFactorService;
use App\Support\RecentAdminAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Profile & security in the self-service area: changing the account's own password, enrolling its
 * own second factor through the shared TOTP implementation, and seeing its own linked identities.
 */
class MeProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'a-longer-new-secret';

    private function user(string $name, array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => $name,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ], $overrides));
    }

    private function clientToken(User $user): AuthToken
    {
        return AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => max(1, (int) $user->credential_version),
            'rustdesk_id' => '123456789',
            'device_name' => 'desk',
            'token' => 'client-token-value',
            'status' => AuthToken::STATUS_ACTIVE,
            'last_used_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
    }

    // --- Password -----------------------------------------------------------------------

    public function test_the_page_renders_with_a_csrf_token_on_every_form(): void
    {
        $user = $this->user('client');

        $response = $this->actingAs($user)->get(route('me.index'))->assertOk();

        $response->assertSee('name="_token"', false);
        $response->assertSee('action="'.route('me.password.update').'"', false);
        $response->assertSee(route('me.two-factor.show'), false);
    }

    public function test_a_client_account_changes_its_own_password_and_other_credentials_are_invalidated(): void
    {
        $user = $this->user('client');
        $token = $this->clientToken($user);
        $before = max(1, (int) $user->credential_version);

        $this->actingAs($user)
            ->post(route('me.password.update'), [
                'current_password' => 'secret12345',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertRedirect(route('me.index'))
            ->assertSessionHas('status');

        $user->refresh();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, (string) $user->password));
        $this->assertGreaterThan($before, (int) $user->credential_version);
        $this->assertSame(AuthToken::STATUS_REVOKED, $token->fresh()->status);

        // The browser that made the change stays signed in: the controller re-seeded the
        // credential marker with the new version, which is the value EnsureCredentialVersion
        // accepts on the next request. (Session continuity between requests cannot be observed
        // here because the suite runs on the in-memory session driver.)
        $this->assertSame(
            max(1, (int) $user->credential_version),
            session(EnsureCredentialVersion::SESSION_KEY),
        );
        $this->assertTrue(Auth::check());
    }

    public function test_a_password_change_signs_out_other_browser_sessions(): void
    {
        $user = $this->user('client');
        config(['session.driver' => 'database']);

        DB::table('sessions')->insert([
            'id' => 'othersessionsession01234', 'user_id' => $user->id,
            'ip_address' => '192.0.2.5', 'user_agent' => 'Other browser',
            'payload' => 'x', 'last_activity' => now()->getTimestamp(),
        ]);

        $this->actingAs($user)
            ->post(route('me.password.update'), [
                'current_password' => 'secret12345',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertRedirect(route('me.index'));

        $this->assertFalse(DB::table('sessions')->where('id', 'othersessionsession01234')->exists());
    }

    public function test_the_current_password_must_be_correct(): void
    {
        $user = $this->user('client');

        $this->actingAs($user)
            ->post(route('me.password.update'), [
                'current_password' => 'not-my-password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
    }

    public function test_the_password_policy_is_enforced(): void
    {
        $user = $this->user('client');

        $this->actingAs($user)
            ->post(route('me.password.update'), [
                'current_password' => 'secret12345',
                'password' => 'short',
                'password_confirmation' => 'short',
            ])
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
    }

    public function test_repeated_wrong_current_passwords_are_rate_limited(): void
    {
        $user = $this->user('client');
        RateLimiter::clear('me-password:'.$user->id.'|127.0.0.1');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($user)
                ->post(route('me.password.update'), [
                    'current_password' => 'wrong-password-'.$attempt,
                    'password' => self::NEW_PASSWORD,
                    'password_confirmation' => self::NEW_PASSWORD,
                ])
                ->assertSessionHasErrors('current_password');
        }

        $this->actingAs($user)
            ->post(route('me.password.update'), [
                'current_password' => 'secret12345',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasErrors('current_password');

        // Even the correct password is refused while the throttle is active.
        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
    }

    public function test_a_federated_account_cannot_set_a_local_password(): void
    {
        $user = $this->user('federated');
        UserThird::create(['user_id' => $user->id, 'op' => 'keycloak', 'open_id' => 'kc-1', 'type' => 'oidc']);

        $this->actingAs($user)
            ->get(route('me.index'))
            ->assertOk()
            ->assertDontSee('action="'.route('me.password.update').'"', false)
            ->assertSee('managed elsewhere');

        $this->actingAs($user)
            ->post(route('me.password.update'), [
                'current_password' => 'secret12345',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasErrors(['password' => AccountCredentialService::FEDERATED_IDENTITY_MESSAGE]);

        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
    }

    public function test_the_password_post_rejects_a_missing_csrf_token(): void
    {
        $user = $this->user('client');

        // Laravel bypasses CSRF while APP_ENV=testing; use a non-test environment for the check.
        $this->app->instance('env', 'local');

        try {
            $this->actingAs($user)
                ->withSession(['_token' => 'expected-token'])
                ->post(route('me.password.update'), [
                    'current_password' => 'secret12345',
                    'password' => self::NEW_PASSWORD,
                    'password_confirmation' => self::NEW_PASSWORD,
                ])
                ->assertStatus(419);
        } finally {
            $this->app->instance('env', 'testing');
        }

        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
    }

    // --- Two-factor ---------------------------------------------------------------------

    public function test_a_client_account_enrolls_in_two_factor_from_its_own_area(): void
    {
        $user = $this->user('client');
        $this->recentlyAuthenticatedAs($user);

        $this->post(route('me.two-factor.enable'))->assertRedirect(route('me.two-factor.show'));
        $secret = $this->setupSecret();

        $this->post(route('me.two-factor.confirm'), ['code' => $this->code($secret)])
            ->assertOk()
            ->assertSee('recovery codes', false);

        $user->refresh();
        $this->assertTrue((bool) $user->two_factor_enabled);
        $this->assertSame(User::LOGIN_VERIFY_TOTP, $user->login_verify);
        $this->assertSame($secret, $user->two_factor_secret);
    }

    public function test_the_two_factor_screen_renders_in_the_self_service_shell(): void
    {
        $user = $this->user('client');
        $this->recentlyAuthenticatedAs($user);

        $response = $this->get(route('me.two-factor.show'))->assertOk();

        $response->assertSee('My account');
        $response->assertSee(route('me.two-factor.enable'), false);
        $response->assertDontSee(route('admin.2fa.enable'), false);
    }

    public function test_the_console_two_factor_screen_still_posts_to_the_console_routes(): void
    {
        $admin = $this->user('boss', ['is_admin' => true]);
        $this->recentlyAuthenticatedAs($admin);

        $response = $this->get(route('admin.2fa.show'))->assertOk();

        $response->assertSee(route('admin.2fa.enable'), false);
        $response->assertSee('Administration');
    }

    // --- Linked identities ---------------------------------------------------------------

    public function test_linked_identities_are_scoped_to_the_signed_in_account(): void
    {
        $user = $this->user('client');
        $other = $this->user('other');

        UserThird::create([
            'user_id' => $user->id, 'op' => 'keycloak', 'open_id' => 'kc-mine',
            'username' => 'mine-at-idp', 'email' => 'mine@example.test', 'type' => 'oidc', 'verified_email' => true,
        ]);
        UserThird::create([
            'user_id' => $other->id, 'op' => 'github', 'open_id' => 'gh-theirs',
            'username' => 'theirs-at-idp', 'email' => 'theirs@example.test', 'type' => 'oauth',
        ]);

        $this->actingAs($user)
            ->get(route('me.index'))
            ->assertOk()
            ->assertSee('mine-at-idp')
            ->assertDontSee('theirs-at-idp');
    }

    // --- Helpers -------------------------------------------------------------------------

    private function code(string $secret): string
    {
        return app(TwoFactorService::class)->currentCode($secret);
    }

    private function setupSecret(): string
    {
        $stored = session('2fa.setup_secret');
        $this->assertIsString($stored);

        $payload = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertIsString($payload['secret'] ?? null);

        return $payload['secret'];
    }

    private function recentlyAuthenticatedAs(User $user): void
    {
        $this->actingAs($user);
        session()->put(EnsureCredentialVersion::SESSION_KEY, max(1, (int) $user->credential_version));
        app(RecentAdminAuthentication::class)->mark(session()->driver(), $user);
        $this->withCookie((string) config('session.cookie'), session()->getId());
    }
}
