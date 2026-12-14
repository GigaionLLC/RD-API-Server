<?php

namespace Tests\Feature;

use App\Models\DeployToken;
use App\Models\Device;
use App\Models\SwitchGrant;
use App\Models\User;
use App\Services\SwitchGrantVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `POST /api/switch-grant` (RustDesk 1.5.0+, contract §9.1).
 *
 * The client signs `"switch-grant\0" id "\0" verifier "\0" timestamp` with the device key it also
 * sends as `pk` at deploy, and only logs whatever comes back. The rule this test pins is the one
 * that matters: never answer `accepted: true` without a signature that verifies against the stored
 * key, and always record the attempt.
 */
class SwitchGrantTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A device key pair plus a signed grant, exactly as `sync.rs` builds them.
     *
     * @param  array{0: string, 1: string}  $keyPair  [public key (base64), secret key (raw)]
     * @return array{id: string, switch_code_verifier: string, timestamp: string, signature: string}
     */
    private function grant(string $id, array $keyPair, ?int $timestamp = null, ?string $verifier = null): array
    {
        $timestamp ??= now()->getTimestamp();
        $verifier ??= base64_encode(hash('sha256', 'switch-grant-verifier'."\0".'switch-code', true));

        $message = "switch-grant\0".$id."\0".$verifier."\0".$timestamp;

        return [
            'id' => $id,
            'switch_code_verifier' => $verifier,
            'timestamp' => (string) $timestamp,
            'signature' => base64_encode(sodium_crypto_sign_detached($message, $keyPair[1])),
        ];
    }

    /**
     * @return array{0: string, 1: string} base64 public key and raw secret key
     */
    private function keyPair(): array
    {
        // libsodium hands the pair back as one 96-byte string: secret key (64) then public key (32).
        $keyPair = sodium_crypto_sign_seed_keypair(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES));
        $secretKey = substr($keyPair, 0, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        $publicKey = substr($keyPair, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);

        return [base64_encode($publicKey), $secretKey];
    }

    private function device(string $id, ?string $publicKey = null): Device
    {
        return Device::create([
            'rustdesk_id' => $id,
            'uuid' => 'switch-uuid',
            'approved' => true,
            'device_pk' => $publicKey,
        ]);
    }

    public function test_a_grant_signed_by_the_stored_device_key_is_accepted_and_recorded(): void
    {
        $keyPair = $this->keyPair();
        $this->device('switch-1', $keyPair[0]);

        $this->postJson('/api/switch-grant', $this->grant('switch-1', $keyPair))
            ->assertOk()
            ->assertExactJson(['accepted' => true]);

        $grant = SwitchGrant::query()->sole();
        $this->assertSame(SwitchGrant::RESULT_ACCEPTED, $grant->result);
        $this->assertTrue($grant->signature_valid);
        $this->assertSame('switch-1', $grant->rustdesk_id);
        // Only the digest of the verifier is stored: the raw value derives from the switch code.
        $this->assertNotSame(
            $this->grant('switch-1', $keyPair)['switch_code_verifier'],
            $grant->verifier_hash,
        );
    }

    public function test_a_signature_from_another_key_is_refused_with_the_server_time(): void
    {
        $stored = $this->keyPair();
        $attacker = $this->keyPair();
        $this->device('switch-2', $stored[0]);

        $this->postJson('/api/switch-grant', $this->grant('switch-2', $attacker))
            ->assertOk()
            ->assertJsonPath('accepted', false)
            ->assertJsonStructure(['accepted', 'server_time']);

        $grant = SwitchGrant::query()->sole();
        $this->assertSame(SwitchGrant::RESULT_SIGNATURE_INVALID, $grant->result);
        $this->assertFalse($grant->signature_valid);
    }

    public function test_a_device_without_a_stored_key_is_never_accepted(): void
    {
        $keyPair = $this->keyPair();
        $this->device('switch-3');

        $this->postJson('/api/switch-grant', $this->grant('switch-3', $keyPair))
            ->assertOk()
            ->assertJsonPath('accepted', false);

        $this->assertSame(SwitchGrant::RESULT_UNVERIFIED, SwitchGrant::query()->sole()->result);
    }

    public function test_a_stale_timestamp_is_answered_with_the_server_time_so_the_client_can_retry(): void
    {
        $keyPair = $this->keyPair();
        $this->device('switch-4', $keyPair[0]);

        $response = $this->postJson('/api/switch-grant', $this->grant('switch-4', $keyPair, now()->getTimestamp() - SwitchGrantVerifier::MAX_CLOCK_SKEW_SECONDS - 60))
            ->assertOk()
            ->assertJsonPath('accepted', false);

        $this->assertSame(SwitchGrant::RESULT_TIMESTAMP_OUT_OF_WINDOW, SwitchGrant::query()->sole()->result);

        // The client retries once, re-signing the timestamp this answer carried.
        $retry = $this->grant('switch-4', $keyPair, (int) $response->json('server_time'));
        $this->postJson('/api/switch-grant', $retry)->assertOk()->assertExactJson(['accepted' => true]);
    }

    public function test_an_unknown_device_and_a_garbage_body_are_refused_and_recorded(): void
    {
        $keyPair = $this->keyPair();

        $this->postJson('/api/switch-grant', $this->grant('nobody-here', $keyPair))
            ->assertOk()
            ->assertJsonPath('accepted', false);
        $this->assertSame(SwitchGrant::RESULT_UNKNOWN_DEVICE, SwitchGrant::query()->latest('id')->first()?->result);

        foreach ([
            [],
            ['id' => 'switch-5', 'switch_code_verifier' => '', 'timestamp' => 'x', 'signature' => 'short'],
            ['id' => ['array'], 'switch_code_verifier' => 'abc', 'timestamp' => '1', 'signature' => str_repeat('a', 64)],
        ] as $body) {
            $this->postJson('/api/switch-grant', $body)->assertOk()->assertJsonPath('accepted', false);
        }

        $this->assertSame(SwitchGrant::RESULT_INVALID_REQUEST, SwitchGrant::query()->latest('id')->first()?->result);
    }

    public function test_deploy_stores_the_device_key_that_makes_verification_possible(): void
    {
        $owner = User::create([
            'username' => 'deploy-owner', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
        $token = DeployToken::create(['user_id' => $owner->id, 'token' => 'deploy-token', 'name' => 'Keys']);
        $keyPair = $this->keyPair();

        $this->withHeader('Authorization', 'Bearer '.$token->token)
            ->postJson('/api/devices/deploy', ['id' => 'deployed-1', 'uuid' => 'deployed-uuid', 'pk' => $keyPair[0]])
            ->assertOk()
            ->assertJsonPath('result', 'OK');

        $device = Device::query()->where('rustdesk_id', 'deployed-1')->sole();
        $this->assertSame($keyPair[0], $device->device_pk);

        // And the grant it signed now verifies.
        $this->postJson('/api/switch-grant', $this->grant('deployed-1', $keyPair))
            ->assertOk()
            ->assertExactJson(['accepted' => true]);
    }

    public function test_a_malformed_key_at_deploy_is_ignored_rather_than_stored(): void
    {
        $owner = User::create([
            'username' => 'deploy-owner-2', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
        $token = DeployToken::create(['user_id' => $owner->id, 'token' => 'deploy-token-2', 'name' => 'Keys']);

        foreach (['not-base64!!', base64_encode(random_bytes(16)), base64_encode(random_bytes(64))] as $bad) {
            $this->withHeader('Authorization', 'Bearer '.$token->token)
                ->postJson('/api/devices/deploy', ['id' => 'deployed-2', 'uuid' => 'deployed-uuid', 'pk' => $bad])
                ->assertOk()
                ->assertJsonPath('result', 'OK');
        }

        $this->assertNull(Device::query()->where('rustdesk_id', 'deployed-2')->sole()->device_pk);
    }
}
