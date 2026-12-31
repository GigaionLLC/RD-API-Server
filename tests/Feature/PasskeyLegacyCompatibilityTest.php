<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * Credentials registered by the releases that shipped web-auth/webauthn-lib 5.4.4 and 5.3.19
 * (release 1.10.0) must keep signing in after the upgrade to 6.0.1. Each fixture is a real
 * credential row captured from that library version, together with the private key its
 * software authenticator still holds.
 */
class PasskeyLegacyCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withCredentials();
    }

    /**
     * @return array<int, array{0: string}>
     */
    public static function legacyLibraries(): array
    {
        return [
            '5.4.4' => ['5.4.4'],
            '5.3.19 (release 1.10.0)' => ['5.3.19'],
        ];
    }

    #[DataProvider('legacyLibraries')]
    public function test_a_stored_credential_from_an_older_library_signs_in(string $library): void
    {
        $fixture = $this->fixture($library);
        $user = $this->owner($fixture);
        $credential = WebAuthnCredential::create($this->storedAttributes($user, $fixture['credential']));

        $options = $this->postJson(route('admin.login.passkey.options'))->assertOk()->json('options');
        $this->assertIsArray($options);

        $authenticator = SoftwareAuthenticator::fromStoredCredential(
            $fixture['credential'],
            (string) $fixture['private_key_pem'],
        );

        $this->postJson(route('admin.login.passkey'), $authenticator->assertion($options))
            ->assertOk()
            ->assertJsonPath('redirect', route('admin.dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame((int) $fixture['credential']['sign_count'] + 1, $credential->refresh()->sign_count);
        $this->assertNotNull($credential->last_used_at);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $library): array
    {
        $path = base_path('tests/Fixtures/webauthn/legacy-'.$library.'.json');
        $this->assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame($library, $decoded['library'] ?? null);

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function owner(array $fixture): User
    {
        $user = new User([
            'username' => (string) $fixture['user']['username'],
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
        $user->id = (int) $fixture['user']['id'];
        $user->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function storedAttributes(User $user, array $stored): array
    {
        return [
            'user_id' => $user->id,
            'credential_id' => $stored['credential_id'],
            'public_key' => $stored['public_key'],
            'user_handle' => $stored['user_handle'],
            'name' => $stored['name'],
            'attestation_type' => $stored['attestation_type'],
            'aaguid' => $stored['aaguid'],
            'transports' => $stored['transports'],
            'sign_count' => $stored['sign_count'],
            'backup_eligible' => $stored['backup_eligible'],
            'backup_status' => $stored['backup_status'],
            'uv_initialized' => $stored['uv_initialized'],
        ];
    }
}
