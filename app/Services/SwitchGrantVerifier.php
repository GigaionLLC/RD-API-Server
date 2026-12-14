<?php

namespace App\Services;

use App\Models\Device;
use App\Models\SwitchGrant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `POST /api/switch-grant` — the RustDesk 1.5.0+ "switch sides" grant.
 *
 * What the client sends (`sync.rs:415-495`): after the user starts a switch-sides flow it mints a
 * uuid, derives `switch_code_verifier = base64(sha256("switch-grant-verifier\0" + base64(sha256(uuid))))`,
 * and posts
 *
 *     { id, switch_code_verifier, timestamp, signature }
 *
 * where `signature` is ed25519 (base64, standard alphabet) over
 *
 *     "switch-grant\0" + id + "\0" + switch_code_verifier + "\0" + timestamp
 *
 * signed with the device's own key pair — the same public half the client sends as `pk` to
 * `POST /api/devices/deploy`. If the answer is `{"accepted": false, "server_time": <unix>}` the
 * client re-signs with that timestamp and retries exactly once; anything else and it only logs.
 *
 * What this server does: verifies the signature against the device key it stored at deploy, and
 * records the attempt either way. It never answers `accepted: true` without a verified signature.
 * Accepting has no effect on this server's own authorization — the Pro `hbbs` is the component that
 * consumes a grant to bypass its ACL, and the open-source `rustdesk-server` has no reader for it —
 * so the endpoint is compatibility and audit, not privilege.
 *
 * Devices enrolled before keys were stored have no `device_pk`, and nothing can be verified for
 * them. They get the same well-formed, non-accepting answer plus a recorded `unverified` row
 * rather than an invented "yes".
 */
class SwitchGrantVerifier
{
    /**
     * How far a grant's timestamp may be from server time.
     *
     * The client itself does not set a wide clock window; answering with our time is how it learns
     * the skew, and it retries with the server's value, so a narrow window costs one extra request
     * and keeps a captured grant useful for minutes rather than days.
     */
    public const MAX_CLOCK_SKEW_SECONDS = 300;

    /** ed25519 signature size, in bytes (fixed by the algorithm). */
    private const SIGNATURE_BYTES = 64;

    /** ed25519 public key size, in bytes. */
    private const PUBLIC_KEY_BYTES = 32;

    private const SIGNED_MESSAGE_PREFIX = "switch-grant\0";

    /**
     * Handle one attempt and return the JSON body to answer with.
     *
     * @param  array<string, mixed>  $input
     * @return array{accepted: bool, server_time?: int}
     */
    public function handle(array $input, ?string $ip): array
    {
        $id = is_string($input['id'] ?? null) ? trim($input['id']) : '';
        $verifier = is_string($input['switch_code_verifier'] ?? null) ? trim($input['switch_code_verifier']) : '';
        $timestamp = $this->timestampOf($input['timestamp'] ?? null);
        $signature = is_string($input['signature'] ?? null) ? trim($input['signature']) : '';

        if (! $this->validIdentityPart($id) || ! $this->validVerifier($verifier) || $timestamp === null || ! $this->validSignature($signature)) {
            $this->record(null, null, SwitchGrant::RESULT_INVALID_REQUEST, $verifier, $timestamp, null, $ip);

            return $this->rejected();
        }

        /** @var Device|null $device */
        $device = Device::query()->where('rustdesk_id', $id)->first();
        if ($device === null) {
            $this->record(null, $id, SwitchGrant::RESULT_UNKNOWN_DEVICE, $verifier, $timestamp, null, $ip);

            return $this->rejected();
        }

        if (abs(now()->getTimestamp() - $timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            $this->record($device, $id, SwitchGrant::RESULT_TIMESTAMP_OUT_OF_WINDOW, $verifier, $timestamp, null, $ip);

            return $this->rejected();
        }

        $publicKey = $this->devicePublicKey($device);
        if ($publicKey === null) {
            // No key on file (enrolled before keys were stored): nothing can be proven, so the grant
            // is not accepted and no privilege is granted. Recorded so an operator can see why.
            $this->record($device, $id, SwitchGrant::RESULT_UNVERIFIED, $verifier, $timestamp, null, $ip);

            return $this->rejected();
        }

        $message = self::SIGNED_MESSAGE_PREFIX.$id."\0".$verifier."\0".$timestamp;

        if (! $this->signatureMatches($signature, $message, $publicKey)) {
            $this->record($device, $id, SwitchGrant::RESULT_SIGNATURE_INVALID, $verifier, $timestamp, false, $ip);

            return $this->rejected();
        }

        $this->record($device, $id, SwitchGrant::RESULT_ACCEPTED, $verifier, $timestamp, true, $ip);

        return ['accepted' => true];
    }

    /**
     * @return array{accepted: bool, server_time: int}
     */
    private function rejected(): array
    {
        return ['accepted' => false, 'server_time' => now()->getTimestamp()];
    }

    /**
     * Verify an ed25519 detached signature over the client's exact signed byte string.
     *
     * Both halves are standard base64 with padding (`crate::encode64` is `base64::encode`), so
     * strict decoding is the right check: a URL-safe or truncated value is a different string, not
     * a variant spelling of the same one.
     */
    private function signatureMatches(string $signature, string $message, string $publicKey): bool
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }

        $rawSignature = base64_decode($signature, true);
        $rawKey = base64_decode($publicKey, true);

        if ($rawSignature === false || strlen($rawSignature) !== self::SIGNATURE_BYTES) {
            return false;
        }

        if ($rawKey === false || strlen($rawKey) !== self::PUBLIC_KEY_BYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($rawSignature, $message, $rawKey);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The device's stored ed25519 public key, or null when it never provided one.
     */
    private function devicePublicKey(Device $device): ?string
    {
        $key = trim((string) $device->device_pk);

        return $key === '' ? null : $key;
    }

    private function timestampOf(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        // The client sends the timestamp as a JSON string (it signs the digits verbatim).
        return preg_match('/^\d{1,19}$/', $value) === 1 ? (int) $value : null;
    }

    private function validIdentityPart(string $value): bool
    {
        return $value !== '' && strlen($value) <= 255;
    }

    private function validVerifier(string $value): bool
    {
        return strlen($value) >= 8 && strlen($value) <= 255 && preg_match('/^[A-Za-z0-9+\/=_-]+$/', $value) === 1;
    }

    private function validSignature(string $value): bool
    {
        return strlen($value) >= 40 && strlen($value) <= 200 && preg_match('/^[A-Za-z0-9+\/=]+$/', $value) === 1;
    }

    /**
     * Store the attempt. The verifier is stored as a digest: it is derived from the switch code, and
     * a plain row of live switch codes would be a credential store this feature does not need.
     */
    private function record(
        ?Device $device,
        ?string $rustdeskId,
        string $result,
        ?string $verifier,
        ?int $timestamp,
        ?bool $signatureValid,
        ?string $ip,
    ): void {
        try {
            SwitchGrant::create([
                'device_id' => $device?->getKey(),
                'rustdesk_id' => $rustdeskId,
                'result' => $result,
                'verifier_hash' => $verifier === null || $verifier === '' ? null : hash('sha256', $verifier),
                'request_timestamp' => $timestamp,
                'signature_valid' => $signatureValid,
                'ip' => $ip,
            ]);
        } catch (Throwable $e) {
            Log::warning('Could not record a switch-grant attempt.', ['error' => $e->getMessage()]);
        }
    }
}
