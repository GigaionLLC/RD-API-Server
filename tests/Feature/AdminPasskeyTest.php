<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Fixtures\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * Passkeys (WebAuthn): registration, self-service management, passwordless sign-in and the
 * passkey second factor.
 *
 * The ceremonies are exercised end to end — a software authenticator produces a real attestation
 * and a real assertion, and the application's own verification has to accept or reject them.
 */
class AdminPasskeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A ceremony is two round trips bound to one session, and a browser's XHR sends the
        // session cookie on both. Without this the JSON helpers would each start a fresh session
        // and the second half of every ceremony would fail for the wrong reason.
        $this->withCredentials();
    }

    public function test_a_passkey_can_be_registered_renamed_and_removed(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;

        $credential = $this->registerPasskey($admin, $authenticator, 'Work laptop');

        $this->assertSame('Work laptop', $credential->name);
        $this->assertSame($authenticator->encodedCredentialId(), $credential->credential_id);
        $this->assertSame('none', $credential->attestation_type);
        $this->assertSame(0, $credential->sign_count);
        $this->assertSame(['internal', 'hybrid'], $credential->transportList());
        $this->assertNull($credential->last_used_at);
        $this->assertSame(1, $admin->passkeys()->count());

        // The page lists it, and never renders the stored public key.
        $this->get(route('admin.2fa.show'))
            ->assertOk()
            ->assertSee('Work laptop')
            ->assertDontSee($credential->public_key);

        $this->put(route('admin.passkeys.update', $credential->id), ['name' => '  Travel   laptop  '])
            ->assertOk();
        $this->assertSame('Travel laptop', $credential->refresh()->name);

        $this->delete(route('admin.passkeys.destroy', $credential->id))->assertOk();
        $this->assertModelMissing($credential);
        $this->assertSame(0, $admin->passkeys()->count());
    }

    public function test_registration_and_removal_require_a_recent_sign_in(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);

        // The window the authenticator-app controls use is the same window passkeys use.
        $this->travel(6)->minutes();

        $this->postJson(route('admin.passkeys.options'))
            ->assertStatus(423)
            ->assertJsonPath('redirect', route('admin.2fa.show'));

        $this->postJson(route('admin.passkeys.store'), ['name' => 'Too late'])
            ->assertStatus(423);

        $this->assertSame(0, WebAuthnCredential::count());
    }

    public function test_a_passkey_registered_on_another_account_cannot_be_registered_again(): void
    {
        $first = $this->admin('first-admin');
        $second = $this->admin('second-admin');
        $authenticator = new SoftwareAuthenticator;

        $this->registerPasskey($first, $authenticator);
        $this->assertSame(1, WebAuthnCredential::count());

        $this->signIn($second);
        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.passkeys.store'), [
            'name' => 'Duplicated',
            'credential' => $authenticator->attestation($options),
        ])->assertStatus(422)->assertJson(['error' => 'That authenticator is already registered — use a different one.']);

        $this->assertSame(1, WebAuthnCredential::count());
        $this->assertSame($first->id, WebAuthnCredential::firstOrFail()->user_id);
    }

    public function test_the_per_account_limit_is_enforced_without_hiding_existing_passkeys(): void
    {
        $admin = $this->admin();

        foreach (range(1, 10) as $index) {
            $this->passkeyRow($admin, "Passkey {$index}");
        }

        $this->signIn($admin);

        $this->postJson(route('admin.passkeys.options'))
            ->assertStatus(422)
            ->assertJson(['error' => 'Remove a passkey before adding another (limit 10).']);

        // Renaming and removing stay available at the limit.
        $existing = $admin->passkeys()->firstOrFail();
        $this->put(route('admin.passkeys.update', $existing->id), ['name' => 'Renamed'])->assertOk();
        $this->delete(route('admin.passkeys.destroy', $existing->id))->assertOk();

        // With room again, registration is offered once more.
        $this->postJson(route('admin.passkeys.options'))->assertOk();
    }

    public function test_managing_a_passkey_owned_by_somebody_else_is_not_found(): void
    {
        $owner = $this->admin('owner');
        $other = $this->admin('other');
        $credential = $this->passkeyRow($owner, 'Owner key');

        $this->signIn($other);

        $this->put(route('admin.passkeys.update', $credential->id), ['name' => 'Hijacked'])->assertNotFound();
        $this->delete(route('admin.passkeys.destroy', $credential->id))->assertNotFound();

        $this->assertSame('Owner key', $credential->refresh()->name);
    }

    public function test_forced_sso_accounts_cannot_register_a_passkey(): void
    {
        $admin = $this->admin('sso-only');
        $this->signIn($admin);

        // The requirement can be switched on for an account that already has a session: the
        // next passkey attempt must refuse rather than hand out a credential it cannot use.
        $admin->forceFill(['force_sso' => true])->save();
        // Drop the guard's cached instance so the next request reads the account as it is now.
        $this->app['auth']->forgetGuards();
        $this->withCookie((string) config('session.cookie'), session()->getId());

        $this->postJson(route('admin.passkeys.options'))
            ->assertForbidden()
            ->assertJsonPath('error', 'This account must sign in via SSO and cannot register a passkey.');

        $this->assertSame(0, WebAuthnCredential::count());
    }

    public function test_passwordless_sign_in_with_a_passkey_records_the_login(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))
            ->assertOk()
            ->assertJsonPath('redirect', route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
        // One attempt row, through the same recorder every other console sign-in uses: the method
        // is what distinguishes a passkey, and the outcome is a completed sign-in.
        $this->assertDatabaseHas('login_logs', [
            'user_id' => $admin->id,
            'status' => LoginLog::STATUS_SUCCESS,
            'method' => LoginLog::METHOD_PASSKEY,
            'client' => LoginLog::CLIENT_CONSOLE,
        ]);

        $credential = $admin->passkeys()->firstOrFail();
        $this->assertSame(1, $credential->sign_count);
        $this->assertNotNull($credential->last_used_at);
        $this->assertNotNull($admin->refresh()->last_login_at);
    }

    public function test_a_passkey_sign_in_is_refused_for_a_disabled_account(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);

        $admin->forceFill(['status' => User::STATUS_DISABLED])->save();
        $this->app['auth']->forgetGuards();
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'Account disabled']);

        $this->assertGuest();
        // A refused attempt is still recorded, exactly as the password path records it.
        $this->assertDatabaseHas('login_logs', [
            'user_id' => $admin->id,
            'status' => LoginLog::STATUS_FAILURE,
            'method' => LoginLog::METHOD_PASSKEY,
        ]);
    }

    public function test_a_passkey_sign_in_for_an_account_without_console_access_lands_on_the_self_service_area(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);

        // Demoted after registering: the credential is still valid, the account may still sign
        // in, and it is sent to the self-service area instead of the console (the console itself
        // stays behind the admin/permission middleware).
        $admin->forceFill(['is_admin' => false])->save();
        $this->app['auth']->forgetGuards();
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))
            ->assertOk()
            ->assertJsonPath('redirect', route('me.index'));

        $this->assertAuthenticatedAs($admin);
        $this->get(route('me.index'))->assertOk();

        // The console gate still refuses the account, and says so on the sign-in page.
        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username');
    }

    public function test_a_passkey_sign_in_is_refused_for_a_forced_sso_account(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);

        $admin->forceFill(['force_sso' => true])->save();
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'This account must sign in via SSO.']);

        $this->assertGuest();
    }

    public function test_an_assertion_cannot_be_replayed(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $assertion = $authenticator->assertion($options);

        $this->postJson(route('admin.login.passkey'), $assertion)->assertOk();
        $this->assertAuthenticatedAs($admin);
        $this->signOutGuest();

        // The same signed assertion, presented again without a fresh challenge.
        $this->postJson(route('admin.login.passkey'), $assertion)
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);
        $this->assertGuest();
    }

    public function test_an_assertion_for_an_earlier_challenge_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        // Sign a challenge from an earlier ceremony, as an attacker replaying a captured
        // response against the challenge the server is currently waiting for would.
        $stale = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($stale);
        $current = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($current);
        $this->assertNotSame($stale['challenge'], $current['challenge']);

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($stale))
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);
        $this->assertGuest();
    }

    public function test_an_unregistered_credential_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        // Same machine, but the authenticator now holds a credential this server never stored.
        $stranger = new SoftwareAuthenticator;
        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.login.passkey'), $stranger->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'That passkey is not registered for this console.']);
        $this->assertGuest();
    }

    public function test_passwordless_sign_in_requires_user_verification(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $this->assertSame('required', $options['userVerification'] ?? null);

        // A security key with no PIN proves presence only: on its own it must not open the console.
        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options, userVerified: false));

        $this->assertGuest();
        $this->assertDatabaseMissing('login_logs', [
            'user_id' => $admin->id,
            'status' => LoginLog::STATUS_SUCCESS,
            'method' => LoginLog::METHOD_PASSKEY,
        ]);
    }

    public function test_a_passkey_second_factor_accepts_presence_without_user_verification(): void
    {
        $admin = $this->admin('with-totp');
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->enableTotp($admin);
        $this->signOutGuest();

        $this->post(route('admin.login'), ['username' => 'with-totp', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.2fa.challenge'));

        $options = $this->postJson(route('admin.2fa.challenge.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $this->assertSame('preferred', $options['userVerification'] ?? null);

        // The password already proved the person; the key adds possession.
        $this->postJson(route('admin.2fa.challenge.passkey'), ['credential' => $authenticator->assertion($options, userVerified: false)])
            ->assertOk()
            ->assertJsonPath('redirect', route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
    }

    public function test_a_passkey_satisfies_the_second_factor_after_the_password(): void
    {
        $admin = $this->admin('with-totp');
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);

        // The authenticator-app factor is switched on after the passkey exists: the point here is
        // what the deferred challenge does for an account that already holds a passkey.
        $this->enableTotp($admin);
        $this->signOutGuest();

        $this->post(route('admin.login'), ['username' => 'with-totp', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.2fa.challenge'));
        $this->assertGuest();

        // The challenge page offers the passkey beside the code field.
        $this->get(route('admin.2fa.challenge'))
            ->assertOk()
            ->assertSee('Use a passkey instead');

        $options = $this->postJson(route('admin.2fa.challenge.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.2fa.challenge.passkey'), ['credential' => $authenticator->assertion($options)])
            ->assertOk()
            ->assertJsonPath('redirect', route('admin.dashboard'));

        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('login_logs', ['user_id' => $admin->id, 'type' => 'account']);
    }

    public function test_the_second_factor_upgrade_refuses_a_passkey_belonging_to_another_account(): void
    {
        $admin = $this->admin('with-totp');
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($admin, $authenticator);
        $this->enableTotp($admin);

        // A second operator, whose own passkey is the only one that may complete their sign-in.
        $stranger = $this->admin('stranger');
        $strangerAuthenticator = new SoftwareAuthenticator;
        $this->registerPasskey($stranger, $strangerAuthenticator);
        $this->signOutGuest();

        $this->post(route('admin.login'), ['username' => 'with-totp', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.2fa.challenge'));

        $options = $this->postJson(route('admin.2fa.challenge.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.2fa.challenge.passkey'), [
            'credential' => $strangerAuthenticator->assertion($options),
        ])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_the_challenge_page_does_not_offer_a_passkey_when_none_is_registered(): void
    {
        $this->admin('no-passkey', [
            'login_verify' => User::LOGIN_VERIFY_TOTP,
            'two_factor_enabled' => true,
            'two_factor_secret' => app(TwoFactorService::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->post(route('admin.login'), ['username' => 'no-passkey', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.2fa.challenge'));

        $this->get(route('admin.2fa.challenge'))
            ->assertOk()
            ->assertDontSee('Use a passkey instead');

        $this->postJson(route('admin.2fa.challenge.passkey.options'))
            ->assertStatus(401)
            ->assertJsonPath('error', 'Your sign-in expired. Sign in again to use a passkey.');
    }

    public function test_registration_with_a_wrong_relying_party_id_is_refused(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);

        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        // The options name this server as the RP; an authenticator that signs the RP ID hash of
        // another domain must not be able to register here.
        $wrongRp = new SoftwareAuthenticator(rpId: 'evil.example');

        $this->postJson(route('admin.passkeys.store'), [
            'name' => 'Wrong RP',
            'credential' => $wrongRp->attestation($options),
        ])->assertStatus(422)->assertJson(['error' => 'The passkey could not be registered. Try again.']);

        $this->assertSame(0, WebAuthnCredential::count());
    }

    public function test_an_assertion_from_a_wrong_origin_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $wrongOrigin = SoftwareAuthenticator::fromStoredCredential(
            $this->storedCredential($credential),
            $authenticator->privateKeyPem(),
            origin: 'https://evil.example',
        );

        $this->postJson(route('admin.login.passkey'), $wrongOrigin->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
    }

    public function test_an_assertion_with_a_wrong_relying_party_id_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $wrongRp = SoftwareAuthenticator::fromStoredCredential(
            $this->storedCredential($credential),
            $authenticator->privateKeyPem(),
            rpId: 'evil.example',
        );

        $this->postJson(route('admin.login.passkey'), $wrongRp->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
    }

    public function test_an_expired_authentication_challenge_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $assertion = $authenticator->assertion($options);

        // The ceremony lives for 300 seconds; a response after that is dead even when signed
        // over the exact challenge that was issued.
        $this->travel(301)->seconds();

        $this->postJson(route('admin.login.passkey'), $assertion)
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
    }

    public function test_an_expired_registration_challenge_is_refused(): void
    {
        config(['webauthn.challenge_ttl_seconds' => 60]);
        $admin = $this->admin();
        $this->signIn($admin);
        $authenticator = new SoftwareAuthenticator;

        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $attestation = $authenticator->attestation($options);

        // Still inside the recent-sign-in window (300s) but past the ceremony's own expiry.
        $this->travel(61)->seconds();

        $this->postJson(route('admin.passkeys.store'), [
            'name' => 'Expired',
            'credential' => $attestation,
        ])->assertStatus(422)->assertJson(['error' => 'The passkey could not be registered. Try again.']);

        $this->assertSame(0, WebAuthnCredential::count());
    }

    public function test_an_assertion_signed_with_a_different_key_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        // Well-formed DER signature over the right data, but made by a different P-256 key.
        $differentKey = new SoftwareAuthenticator(
            credentialId: $credential->credential_id,
            userHandle: $credential->user_handle,
        );

        $this->postJson(route('admin.login.passkey'), $differentKey->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
    }

    public function test_an_assertion_signed_over_different_data_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        // The right key makes a well-formed signature, but not over the returned challenge data.
        $assertion = $authenticator->assertion($options, signedPayload: 'some other signed bytes');

        $this->postJson(route('admin.login.passkey'), $assertion)
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
    }

    public function test_an_assertion_with_a_malformed_signature_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $assertion = $authenticator->assertion($options);

        $signature = $this->base64UrlDecode((string) $assertion['response']['signature']);
        $signature[0] = chr(ord($signature[0]) ^ 0xFF);
        $assertion['response']['signature'] = $this->base64UrlEncode($signature);

        $this->postJson(route('admin.login.passkey'), $assertion)
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
    }

    public function test_an_empty_allowed_origins_config_refuses_every_origin(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        config(['webauthn.allowed_origins' => []]);

        // https://localhost would satisfy the library's fallback check against rpId/request
        // host; the app must fail closed instead of accepting it.
        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $httpsLocalhost = SoftwareAuthenticator::fromStoredCredential(
            $this->storedCredential($credential),
            $authenticator->privateKeyPem(),
            origin: 'https://localhost',
        );

        $this->postJson(route('admin.login.passkey'), $httpsLocalhost->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);

        $this->signIn($admin);
        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $httpsRegistration = new SoftwareAuthenticator(origin: 'https://localhost');

        $this->postJson(route('admin.passkeys.store'), [
            'name' => 'No origins',
            'credential' => $httpsRegistration->attestation($options),
        ])->assertStatus(422)->assertJson(['error' => 'The passkey could not be registered. Try again.']);

        $this->assertSame(1, WebAuthnCredential::count());
    }

    public function test_an_assertion_with_a_signature_counter_going_backwards_is_refused(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))->assertOk();
        $this->assertAuthenticatedAs($admin);
        $this->assertSame(1, $credential->refresh()->sign_count);
        $this->signOutGuest();

        // A cloned or reset authenticator reuses a counter the server has already seen.
        $authenticator->setSignCount(0);
        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))
            ->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);

        $this->assertGuest();
        $this->assertSame(1, $credential->refresh()->sign_count);
    }

    /**
     * @return array{credential_id: string, user_handle: string, sign_count: int}
     */
    private function storedCredential(WebAuthnCredential $credential): array
    {
        return [
            'credential_id' => $credential->credential_id,
            'user_handle' => $credential->user_handle,
            'sign_count' => $credential->sign_count,
        ];
    }

    private function base64UrlDecode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $decoded = base64_decode($padded, true);
        $this->assertIsString($decoded);

        return (string) $decoded;
    }

    private function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function admin(string $username = 'admin', array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => $username,
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ], $overrides));
    }

    /**
     * Sign in through the console login, which leaves the session exactly as a browser would:
     * the authenticated account, the credential marker and the recent-sign-in window.
     */
    private function signIn(User $user, string $password = 'secret12345'): void
    {
        if (Auth::check()) {
            // The console's login page is unreachable while signed in, and a user switch is a
            // logout followed by a fresh sign-in — which is also what arms the recent-sign-in
            // window for the new account.
            $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        }

        $this->post(route('admin.login'), ['username' => $user->username, 'password' => $password])
            ->assertRedirect(route('admin.dashboard'));

        $this->withCookie((string) config('session.cookie'), session()->getId());
    }

    /**
     * Turn on the authenticator-app factor for an existing account.
     */
    private function enableTotp(User $user): void
    {
        $user->forceFill([
            'login_verify' => User::LOGIN_VERIFY_TOTP,
            'two_factor_enabled' => true,
            'two_factor_secret' => app(TwoFactorService::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->app['auth']->forgetGuards();
    }

    private function signOutGuest(): void
    {
        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->assertGuest();
        $this->withCookie((string) config('session.cookie'), session()->getId());
    }

    private function registerPasskey(User $user, SoftwareAuthenticator $authenticator, string $name = 'Laptop'): WebAuthnCredential
    {
        $this->signIn($user);

        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $this->postJson(route('admin.passkeys.store'), [
            'name' => $name,
            'credential' => $authenticator->attestation($options),
        ])->assertOk()->assertJsonPath('redirect', route('admin.2fa.show'));

        return WebAuthnCredential::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    private function passkeyRow(User $user, string $name): WebAuthnCredential
    {
        return WebAuthnCredential::create([
            'user_id' => $user->id,
            'credential_id' => rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '='),
            'public_key' => base64_encode(random_bytes(64)),
            'user_handle' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'name' => $name,
            'attestation_type' => 'none',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'transports' => 'internal',
            'sign_count' => 0,
        ]);
    }
}
