<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebAuthnCredential;
use CBOR\ByteStringObject;
use CBOR\Encoder;
use CBOR\MapObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * GHSA-g5f9-xc77-6mhq: maps nested through their keys made CBOR decoding take
 * seconds. Registration needs a signed-in operator; assertion handling decodes
 * CBOR only after resolveCredential finds a stored credential id, so an unknown
 * credential id is refused first.
 */
class PasskeyCborDosTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Generous bound: the slow cbor-php 3.5.1 request takes >3 s on the ~160 kB
     * document below, while the fixed 3.5.2 request takes <0.1 s.
     */
    private const MAX_ACCEPTED_SECONDS = 1.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withCredentials();
    }

    public function test_registration_with_nested_cbor_extension_is_refused_quickly(): void
    {
        $admin = $this->admin();
        $this->signIn($admin);

        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $credentialId = random_bytes(16);
        $attestationObject = (new Encoder)->encode([
            'fmt' => 'none',
            'attStmt' => MapObject::create([]),
            'authData' => ByteStringObject::create($this->maliciousAuthenticatorData()),
        ]);
        $payload = [
            'id' => $this->base64Url($credentialId),
            'rawId' => $this->base64Url($credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $this->base64Url(json_encode([
                    'type' => 'webauthn.create',
                    'challenge' => $options['challenge'],
                    'origin' => 'http://localhost',
                    'crossOrigin' => false,
                ], JSON_THROW_ON_ERROR)),
                'attestationObject' => $this->base64Url($attestationObject),
                'transports' => ['internal'],
            ],
            'clientExtensionResults' => [],
        ];

        $started = hrtime(true);
        $response = $this->postJson(route('admin.passkeys.store'), [
            'name' => 'Nested CBOR',
            'credential' => $payload,
        ]);
        $elapsed = (hrtime(true) - $started) / 1e9;

        $response->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be registered. Try again.']);
        $this->assertSame(0, WebAuthnCredential::count());
        $this->assertLessThan(
            self::MAX_ACCEPTED_SECONDS,
            $elapsed,
            sprintf('CBOR decoding took %.3f s (limit %.2f s).', $elapsed, self::MAX_ACCEPTED_SECONDS),
        );
    }

    public function test_known_credential_sign_in_with_nested_cbor_extension_is_refused_quickly(): void
    {
        $admin = $this->admin();
        $authenticator = new SoftwareAuthenticator;
        $credential = $this->registerPasskey($admin, $authenticator);
        $this->signOutGuest();

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $payload = $this->assertionPayload($options, $credential->credential_id, $credential->user_handle);

        $started = hrtime(true);
        $response = $this->postJson(route('admin.login.passkey'), $payload);
        $elapsed = (hrtime(true) - $started) / 1e9;

        $response->assertStatus(422)
            ->assertJson(['error' => 'The passkey could not be verified. Try again.']);
        $this->assertGuest();
        $this->assertSame(0, $credential->refresh()->sign_count);
        $this->assertLessThan(
            self::MAX_ACCEPTED_SECONDS,
            $elapsed,
            sprintf('CBOR decoding took %.3f s (limit %.2f s).', $elapsed, self::MAX_ACCEPTED_SECONDS),
        );
    }

    public function test_an_unknown_credential_id_is_refused_before_cbor_decoding(): void
    {
        $this->admin();
        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $payload = $this->assertionPayload($options, $this->base64Url(random_bytes(32)), $this->base64Url(random_bytes(32)));

        $started = hrtime(true);
        $response = $this->postJson(route('admin.login.passkey'), $payload);
        $elapsed = (hrtime(true) - $started) / 1e9;

        // PasskeyController::login resolves the credential before completeAuthentication,
        // so the malicious CBOR is never decoded for an unknown rawId.
        $response->assertStatus(422)
            ->assertJson(['error' => 'That passkey is not registered for this console.']);
        $this->assertGuest();
        $this->assertLessThan(self::MAX_ACCEPTED_SECONDS, $elapsed, sprintf('Unknown credential handling took %.3f s.', $elapsed));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function assertionPayload(array $options, string $credentialId, string $userHandle): array
    {
        return [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $this->base64Url(json_encode([
                    'type' => 'webauthn.get',
                    'challenge' => $options['challenge'],
                    'origin' => 'http://localhost',
                    'crossOrigin' => false,
                ], JSON_THROW_ON_ERROR)),
                'authenticatorData' => $this->base64Url($this->maliciousAuthenticatorData()),
                'signature' => $this->base64Url(random_bytes(64)),
                'userHandle' => $userHandle,
            ],
            'clientExtensionResults' => [],
        ];
    }

    /**
     * Authenticator data with the ED flag and a ~160 kB extension CBOR document of
     * 990 maps nested through their keys (the GHSA-g5f9-xc77-6mhq shape).
     */
    private function maliciousAuthenticatorData(): string
    {
        $nested = str_repeat("\xA1", 990)
            ."\x5A".pack('N', 160000).str_repeat('a', 160000)
            .str_repeat("\x00", 990);

        return str_repeat("\x00", 32)."\x80".pack('N', 0).$nested;
    }

    private function admin(): User
    {
        return User::create([
            'username' => 'admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function signIn(User $user): void
    {
        $this->post(route('admin.login'), ['username' => $user->username, 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));
        $this->withCookie((string) config('session.cookie'), session()->getId());
    }

    private function signOutGuest(): void
    {
        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->assertGuest();
        $this->withCookie((string) config('session.cookie'), session()->getId());
    }

    private function registerPasskey(User $user, SoftwareAuthenticator $authenticator): WebAuthnCredential
    {
        $this->signIn($user);
        $options = $this->postJson(route('admin.passkeys.options'))->assertOk()->json('options');
        $this->assertIsArray($options);
        $this->postJson(route('admin.passkeys.store'), [
            'name' => 'Laptop',
            'credential' => $authenticator->attestation($options),
        ])->assertOk();

        return WebAuthnCredential::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    private function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
