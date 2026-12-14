<?php

namespace Tests\Feature;

use App\Models\AddressBook;
use App\Models\AdminRole;
use App\Models\ApiKey;
use App\Models\LdapIdentity;
use App\Models\OauthProvider;
use App\Models\SsoRoleMapping;
use App\Models\User;
use App\Services\TwoFactorService;
use App\Support\SensitiveActionConfirmation;
use App\Support\SsoGroupKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * The confirmation gate in front of sensitive console changes.
 *
 * Task requirement: creating/rotating API keys, changing roles/permissions, resetting another
 * account's password or second factor, changing SSO/LDAP wiring, deleting users and granting
 * address-book sharing must each require a fresh proof of identity (password, authenticator code
 * or passkey) that stays valid for ten minutes.
 */
class SensitiveActionConfirmationTest extends TestCase
{
    use RefreshDatabase;

    /** Routes the lane brief names, mapped to the permission each already required. */
    private const SENSITIVE_ROUTES = [
        'admin.api-keys.store',
        'admin.api-keys.rotate',
        'admin.roles.store',
        'admin.roles.update',
        'admin.roles.destroy',
        'admin.users.password',
        'admin.users.destroy',
        'admin.oauth-providers.store',
        'admin.oauth-providers.update',
        'admin.oauth-providers.destroy',
        'admin.sso-role-mappings.store',
        'admin.sso-role-mappings.update',
        'admin.sso-role-mappings.destroy',
        'admin.address-books.sharing',
        'admin.address-books.collaborators.store',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
    }

    public function test_every_sensitive_console_route_carries_the_confirmation_gate(): void
    {
        foreach (self::SENSITIVE_ROUTES as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route {$name} no longer exists.");
            $this->assertContains(
                'sensitive.confirm',
                $route->gatherMiddleware(),
                "Route {$name} is not behind the sensitive-action confirmation.",
            );
        }
    }

    public function test_a_read_only_page_is_never_gated(): void
    {
        foreach (['admin.api-keys.index', 'admin.2fa.show', 'admin.users.index', 'admin.dashboard'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertNotContains('sensitive.confirm', $route->gatherMiddleware(), "Route {$name} is gated.");
        }
    }

    public function test_an_unconfirmed_change_is_refused_and_sends_the_operator_to_confirm(): void
    {
        $admin = $this->signIn();

        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertRedirect(route('admin.confirm.show'));

        $this->assertSame(0, ApiKey::count());
        $this->assertSame(route('admin.dashboard'), session('url.intended'));
    }

    public function test_json_callers_get_a_locked_status_and_the_confirmation_url(): void
    {
        $this->signIn();

        $this->postJson(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertStatus(423)
            ->assertJson([
                'error' => 'Confirm your identity to continue.',
                'redirect' => route('admin.confirm.show'),
            ]);

        $this->assertSame(0, ApiKey::count());
    }

    public function test_the_return_url_falls_back_to_the_dashboard_for_a_foreign_referrer(): void
    {
        $this->signIn();

        $this->post(
            route('admin.api-keys.store'),
            ['name' => 'CI', 'scopes' => ['devices.read']],
            ['referer' => 'https://evil.example/admin/api-keys'],
        )->assertRedirect(route('admin.confirm.show'));

        // An off-site referrer must never become the destination after confirming.
        $this->assertSame(route('admin.dashboard'), session('url.intended'));
    }

    public function test_the_confirmation_page_offers_only_the_methods_the_account_has(): void
    {
        $admin = $this->signIn();

        $this->get(route('admin.confirm.show'))
            ->assertOk()
            ->assertSee("Confirm it's you", false)
            ->assertSee('Confirm with password')
            ->assertDontSee('Confirm with a code')
            ->assertDontSee('Confirm with a passkey')
            ->assertHeader('Cache-Control', 'no-store, private');

        $secret = app(TwoFactorService::class)->generateSecret();
        $admin->forceFill([
            'login_verify' => User::LOGIN_VERIFY_TOTP,
            'two_factor_enabled' => true,
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $this->app['auth']->forgetGuards();

        $this->get(route('admin.confirm.show'))
            ->assertOk()
            ->assertSee('Confirm with a code');
    }

    public function test_a_federated_account_is_not_offered_a_password_field(): void
    {
        $admin = $this->signIn('ldap-admin');
        LdapIdentity::create([
            'user_id' => $admin->id,
            'provider' => 'default',
            'subject_hash' => hash('sha256', 'ldap-subject'),
        ]);

        $this->get(route('admin.confirm.show'))
            ->assertOk()
            ->assertDontSee('Confirm with password')
            // The fallback the console already had for such accounts stays available.
            ->assertSee('Sign out and sign in again');
    }

    public function test_confirming_with_the_password_unlocks_the_action(): void
    {
        $this->signIn();

        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertRedirect(route('admin.confirm.show'));

        $this->post(route('admin.confirm.store'), ['method' => 'password', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('password');
        $this->assertSame(0, ApiKey::count());

        $this->post(route('admin.confirm.store'), ['method' => 'password', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));

        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertSessionHas('new_api_key');
        $this->assertSame(1, ApiKey::count());
    }

    public function test_confirming_with_an_authenticator_code_unlocks_the_action(): void
    {
        $admin = $this->signIn();
        $secret = app(TwoFactorService::class)->generateSecret();
        $admin->forceFill([
            'login_verify' => User::LOGIN_VERIFY_TOTP,
            'two_factor_enabled' => true,
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $this->app['auth']->forgetGuards();

        $this->post(route('admin.roles.store'), [
            'name' => 'Scoped role',
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => ['devices.view'],
        ])->assertRedirect(route('admin.confirm.show'));
        $this->assertSame(0, AdminRole::count());

        $this->post(route('admin.confirm.store'), [
            'method' => 'totp',
            'code' => app(TwoFactorService::class)->currentCode($secret),
        ])->assertRedirect(route('admin.dashboard'));

        $this->post(route('admin.roles.store'), [
            'name' => 'Scoped role',
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => ['devices.view'],
        ])->assertRedirect(route('admin.roles.index'));
        $this->assertSame(1, AdminRole::count());
    }

    public function test_confirming_with_a_passkey_unlocks_the_action(): void
    {
        $admin = $this->signIn();
        $authenticator = new SoftwareAuthenticator;

        // Register a passkey while the sign-in is still recent.
        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $this->postJson(route('admin.passkeys.store'), [
            'name' => 'Confirm key',
            'credential' => $authenticator->attestation($options),
        ])->assertOk();

        // A sensitive action is still refused, and the confirmation page offers the passkey.
        $this->delete(route('admin.users.destroy', $this->otherUser()))
            ->assertRedirect(route('admin.confirm.show'));
        $this->get(route('admin.confirm.show'))->assertOk()->assertSee('Confirm with a passkey');

        $options = $this->postJson(route('admin.confirm.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.confirm.passkey'), ['credential' => $authenticator->assertion($options)])
            ->assertOk()
            ->assertJsonPath('redirect', route('admin.dashboard'));

        $this->assertTrue($admin->passkeys()->firstOrFail()->last_used_at !== null);
        $this->assertSame(1, $admin->passkeys()->count());
    }

    public function test_the_confirmation_expires_after_ten_minutes(): void
    {
        $this->signIn();
        $this->post(route('admin.confirm.store'), ['method' => 'password', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));

        // Still covered just inside the window.
        $this->travel(9)->minutes();
        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertSessionHas('new_api_key');

        // Replaced password? No — the window itself ran out.
        $this->travel(2)->minutes();
        $this->post(route('admin.api-keys.store'), ['name' => 'Late', 'scopes' => ['devices.read']])
            ->assertRedirect(route('admin.confirm.show'));
        $this->assertSame(1, ApiKey::count());
    }

    public function test_replacing_the_password_invalidates_an_existing_confirmation(): void
    {
        $admin = $this->signIn();
        $confirmation = app(SensitiveActionConfirmation::class);

        $this->post(route('admin.confirm.store'), ['method' => 'password', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertTrue($confirmation->isConfirmed(session()->driver(), $admin));

        // Any credential rotation bumps the version the marker is bound to, so the confirmation is
        // spent even though its own ten-minute window has not run out.
        $admin->forceFill(['credential_version' => 2])->save();
        $this->app['auth']->forgetGuards();

        $this->assertFalse($confirmation->isConfirmed(session()->driver(), $admin->fresh()));

        // Behaviourally the session is signed out by the credential-version guard, which is the
        // bluntest form of the same answer: the action does not happen.
        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username');
        $this->assertSame(0, ApiKey::count());
    }

    public function test_a_forged_or_unreadable_marker_is_ignored(): void
    {
        $admin = $this->signIn();

        session()->put(SensitiveActionConfirmation::SESSION_KEY, 'not-valid-ciphertext');

        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertRedirect(route('admin.confirm.show'));
        $this->assertFalse(session()->has(SensitiveActionConfirmation::SESSION_KEY));
        $this->assertSame(0, ApiKey::count());
        $this->assertSame(1, (int) $admin->fresh()->credential_version);
    }

    public function test_a_marker_issued_for_another_account_is_refused(): void
    {
        $admin = $this->signIn();
        $other = $this->otherUser('other-admin');

        // A marker minted for somebody else must not unlock this account's actions.
        app(SensitiveActionConfirmation::class)->mark(session()->driver(), $other);

        $this->post(route('admin.api-keys.store'), ['name' => 'CI', 'scopes' => ['devices.read']])
            ->assertRedirect(route('admin.confirm.show'));
        $this->assertSame(0, ApiKey::count());
        $this->assertSame($admin->id, Auth::id());
    }

    public function test_each_sensitive_action_family_is_gated_behaviourally(): void
    {
        $this->signIn();
        $victim = $this->otherUser('victim');
        $book = AddressBook::create(['user_id' => $victim->id, 'name' => 'Team']);
        $role = AdminRole::create([
            'name' => 'Helpdesk', 'type' => AdminRole::TYPE_INDIVIDUAL, 'scope' => [], 'perms' => [],
        ]);
        $provider = OauthProvider::create([
            'op' => 'authentik', 'type' => 'oidc', 'issuer' => 'https://identity.example',
            'client_id' => 'client', 'client_secret' => Str::random(40), 'enabled' => true,
        ]);
        $mapping = SsoRoleMapping::create([
            'provider_kind' => 'oidc', 'provider_key' => 'authentik',
            'group_value' => 'admins', 'group_key' => SsoGroupKey::digest('oidc', 'admins'),
            'admin_role_id' => $role->id, 'enabled' => true,
        ]);
        [$plain, $prefix, $hash] = ApiKey::generateSecret();
        $key = ApiKey::create([
            'user_id' => Auth::id(), 'name' => 'Existing', 'scopes' => ['devices.read'],
            'token_hash' => $hash, 'prefix' => $prefix,
        ]);

        $actions = [
            'delete a user' => ['delete', route('admin.users.destroy', $victim), []],
            'reset another password' => ['put', route('admin.users.password', $victim), ['password' => 'replacement-password']],
            'delete a role' => ['delete', route('admin.roles.destroy', $role), []],
            'update a role' => ['put', route('admin.roles.update', $role), ['name' => 'Renamed', 'perms' => ['devices.view']]],
            'grant address-book sharing' => ['put', route('admin.address-books.sharing', $book), ['is_shared' => '1']],
            'delete an SSO provider' => ['delete', route('admin.oauth-providers.destroy', $provider), []],
            're-target an SSO mapping' => ['delete', route('admin.sso-role-mappings.destroy', $mapping), []],
            'rotate an API key' => ['post', route('admin.api-keys.rotate', $key), []],
        ];

        foreach ($actions as $label => [$method, $url, $payload]) {
            $this->{$method}($url, $payload)
                ->assertRedirect(route('admin.confirm.show'));
        }

        $this->assertNotNull($victim->fresh(), 'The unconfirmed delete took effect.');
        $this->assertSame('Helpdesk', $role->refresh()->name);
        $this->assertSame('client', $provider->refresh()->client_id);
        $this->assertModelExists($mapping);
        $this->assertFalse((bool) $book->refresh()->is_shared);
        $this->assertSame('Existing', $key->refresh()->name);
    }

    private function signIn(string $username = 'confirm-admin'): User
    {
        $admin = User::create([
            'username' => $username,
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);

        $this->post(route('admin.login'), ['username' => $username, 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));
        $this->withCookie((string) config('session.cookie'), session()->getId());

        return $admin;
    }

    private function otherUser(string $username = 'victim'): User
    {
        return User::create([
            'username' => $username,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ]);
    }
}
