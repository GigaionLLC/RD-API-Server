<?php

namespace Tests\Fixtures;

use CBOR\ByteStringObject;
use CBOR\Encoder;
use CBOR\MapObject;
use RuntimeException;

/**
 * A software WebAuthn authenticator, so the passkey ceremonies can be tested without a browser.
 *
 * The console verifies real attestations and assertions, which means the tests must supply real
 * ones: this holds an ES256 key pair and produces exactly what a platform authenticator returns
 * from `navigator.credentials.create()` (a "none" attestation carrying the public key) and from
 * `navigator.credentials.get()` (an assertion signed over the authenticator data and the
 * client-data hash). Everything else — challenges, origins, user handles, counters — is driven
 * by the options the application itself issued.
 */
final class SoftwareAuthenticator
{
    private const FLAG_USER_PRESENT = 0x01;

    private const FLAG_USER_VERIFIED = 0x04;

    private const FLAG_ATTESTED_CREDENTIAL_DATA = 0x40;

    private \OpenSSLAsymmetricKey $privateKey;

    private string $credentialId;

    private string $userHandle = '';

    private int $signCount = 0;

    public function __construct(
        private readonly string $rpId = 'localhost',
        private readonly string $origin = 'http://localhost',
        ?string $privateKeyPem = null,
        ?string $credentialId = null,
        ?string $userHandle = null,
        int $signCount = 0,
    ) {
        if ($privateKeyPem !== null) {
            $key = openssl_pkey_get_private($privateKeyPem);
            if ($key === false) {
                throw new RuntimeException('The test authenticator could not load its P-256 key.');
            }

            $this->privateKey = $key;
            $this->credentialId = $credentialId !== null ? self::decode($credentialId) : random_bytes(32);
            $this->userHandle = $userHandle ?? '';
            $this->signCount = max(0, $signCount);

            return;
        }

        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if ($key === false) {
            throw new RuntimeException('The test authenticator could not create a P-256 key.');
        }

        $this->privateKey = $key;
        $this->credentialId = $credentialId !== null ? self::decode($credentialId) : random_bytes(32);
        $this->userHandle = $userHandle ?? '';
        $this->signCount = max(0, $signCount);
    }

    /**
     * Rebuild the authenticator that owns a credential row stored by an earlier release.
     *
     * @param  array<string, mixed>  $credential  a stored credential (id, user handle and counter as
     *                                            the server persists them)
     */
    public static function fromStoredCredential(
        array $credential,
        string $privateKeyPem,
        string $rpId = 'localhost',
        string $origin = 'http://localhost',
    ): self {
        return new self(
            $rpId,
            $origin,
            $privateKeyPem,
            (string) $credential['credential_id'],
            is_string($credential['user_handle'] ?? null) ? $credential['user_handle'] : null,
            (int) ($credential['sign_count'] ?? 0),
        );
    }

    /**
     * The credential the browser would post back from navigator.credentials.create().
     *
     * @param  array<string, mixed>  $options  the creation options the application returned
     * @return array<string, mixed>
     */
    public function attestation(array $options): array
    {
        $challenge = (string) ($options['challenge'] ?? '');
        $this->userHandle = (string) ($options['user']['id'] ?? '');

        $clientDataJSON = $this->clientData('webauthn.create', $challenge);
        $attestationObject = (new Encoder)->encode([
            'fmt' => 'none',
            'attStmt' => MapObject::create([]),
            'authData' => ByteStringObject::create($this->attestedAuthenticatorData()),
        ]);

        return [
            'id' => $this->encodedCredentialId(),
            'rawId' => $this->encodedCredentialId(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $this->encode($clientDataJSON),
                'attestationObject' => $this->encode($attestationObject),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => [],
        ];
    }

    /**
     * The assertion the browser would post back from navigator.credentials.get().
     *
     * @param  array<string, mixed>  $options  the request options the application returned
     * @param  bool  $userVerified  false models a security key without a PIN (presence only)
     * @param  string|null  $signedPayload  replace the signed bytes without changing the response
     *                                      (a well-formed signature over different data)
     * @return array<string, mixed>
     */
    public function assertion(array $options, bool $userVerified = true, ?string $signedPayload = null): array
    {
        $challenge = (string) ($options['challenge'] ?? '');
        $clientDataJSON = $this->clientData('webauthn.get', $challenge);

        $this->signCount++;
        $authenticatorData = $this->authenticatorData(self::FLAG_USER_PRESENT | ($userVerified ? self::FLAG_USER_VERIFIED : 0));

        $signature = '';
        $signed = openssl_sign(
            $signedPayload ?? $authenticatorData.hash('sha256', $clientDataJSON, true),
            $signature,
            $this->privateKey,
            OPENSSL_ALGO_SHA256,
        );
        if ($signed === false) {
            throw new RuntimeException('The test authenticator could not sign the assertion.');
        }

        return [
            'id' => $this->encodedCredentialId(),
            'rawId' => $this->encodedCredentialId(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $this->encode($clientDataJSON),
                'authenticatorData' => $this->encode($authenticatorData),
                'signature' => $this->encode($signature),
                'userHandle' => $this->userHandle !== '' ? $this->userHandle : null,
            ],
            'clientExtensionResults' => [],
        ];
    }

    public function encodedCredentialId(): string
    {
        return $this->encode($this->credentialId);
    }

    public function encodedUserHandle(): string
    {
        return $this->userHandle;
    }

    public function privateKeyPem(): string
    {
        $pem = '';
        if (! openssl_pkey_export($this->privateKey, $pem)) {
            throw new RuntimeException('The test authenticator could not export its P-256 key.');
        }

        return $pem;
    }

    /**
     * Rewind the signature counter, to model a cloned or reset authenticator.
     */
    public function setSignCount(int $signCount): void
    {
        $this->signCount = max(0, $signCount);
    }

    private static function decode(string $encoded): string
    {
        $padded = strtr($encoded, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new RuntimeException('The test value is not valid base64url.');
        }

        return $decoded;
    }

    /**
     * Replace the credential id, to simulate a registered credential whose record was removed.
     */
    public function forgetCredential(): void
    {
        $this->credentialId = random_bytes(32);
    }

    public function signCount(): int
    {
        return $this->signCount;
    }

    private function attestedAuthenticatorData(): string
    {
        $aaguid = str_repeat("\0", 16);
        $credentialLength = pack('n', strlen($this->credentialId));

        return $this->authenticatorData(self::FLAG_USER_PRESENT | self::FLAG_USER_VERIFIED | self::FLAG_ATTESTED_CREDENTIAL_DATA)
            .$aaguid
            .$credentialLength
            .$this->credentialId
            .$this->coseKey();
    }

    private function authenticatorData(int $flags): string
    {
        return hash('sha256', $this->rpId, true)
            .chr($flags)
            .pack('N', $this->signCount);
    }

    /**
     * The public half of the key as a COSE_Key map: ES256 over the P-256 curve.
     */
    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->privateKey);
        $ec = is_array($details) ? ($details['ec'] ?? null) : null;
        if (! is_array($ec) || ! isset($ec['x'], $ec['y'])) {
            throw new RuntimeException('The test authenticator key has no EC coordinates.');
        }

        // OpenSSL drops leading zero bytes, so roughly one key in 128 has a 31-byte coordinate.
        // A real authenticator always sends fixed-width P-256 coordinates; pad to 32 bytes or the
        // test fails at random (it did on CI for 1.10.0-beta.7).
        $x = str_pad((string) $ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string) $ec['y'], 32, "\0", STR_PAD_LEFT);

        return (new Encoder)->encode([
            1 => 2,     // kty: EC2
            3 => -7,    // alg: ES256
            -1 => 1,    // crv: P-256
            -2 => ByteStringObject::create($x),
            -3 => ByteStringObject::create($y),
        ]);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $this->origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
