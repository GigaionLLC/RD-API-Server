<?php

namespace App\Services;

use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;
use Webauthn\Util\Base64;

/**
 * WebAuthn ceremonies for console passkeys.
 *
 * The server only ever holds public keys: registration validates the attestation object and
 * stores the credential's public key, and sign-in validates a signature the user's
 * authenticator made over a server-issued challenge. Attestation is requested as "none" (we
 * are not verifying authenticator provenance) and user verification is "preferred", so a
 * passkey proves presence plus, where the authenticator supports it, a biometric or PIN.
 *
 * Ceremony state (challenge and options) lives encrypted in the session and is bound to the
 * account, its credential version and a short expiry, so a started ceremony cannot be
 * completed from another session or after a credential change.
 */
final class PasskeyService
{
    /** Session key holding the started ceremony. */
    public const SESSION_KEY = 'webauthn.ceremony';

    private const CEREMONY_VERSION = 1;

    private const PURPOSE_REGISTER = 'register';

    private const PURPOSE_AUTHENTICATE = 'authenticate';

    /** Lifetime of a started ceremony in seconds (browser prompt + user interaction). */
    private const CEREMONY_LIFETIME_SECONDS = 300;

    /** Algorithm identifiers a passkey may use: ECDSA P-256 and RSASSA-PKCS1-v1_5. */
    private const ALGORITHMS = [-7, -257];

    /** Transports the WebAuthn API may report, per the client data specification. */
    private const TRANSPORTS = ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card'];

    private (NormalizerInterface&DenormalizerInterface)|null $serializer = null;

    private ?AttestationStatementSupportManager $attestations = null;

    public function rpId(): string
    {
        $configured = trim((string) config('webauthn.rp_id', ''));

        return $configured !== '' ? $configured : 'localhost';
    }

    /**
     * @return list<string>
     */
    public function allowedOrigins(): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $origin): string => is_string($origin) ? trim($origin) : '',
            (array) config('webauthn.allowed_origins', []),
        )));
    }

    /**
     * Start a registration ceremony and return the options the browser passes to
     * navigator.credentials.create().
     *
     * @return array<string, mixed>
     */
    public function startRegistration(Session $session, User $user): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->rpId()),
            PublicKeyCredentialUserEntity::create(
                (string) $user->username,
                $this->userHandle($user),
                (string) ($user->display_name ?: $user->username),
            ),
            random_bytes(32),
            array_map(
                static fn (int $algorithm): PublicKeyCredentialParameters => PublicKeyCredentialParameters::createPk($algorithm),
                self::ALGORITHMS,
            ),
            AuthenticatorSelectionCriteria::create(
                AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_NO_PREFERENCE,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
                // A passkey is a discoverable credential by definition: requiring the resident
                // key is what lets the account be identified from the credential alone on the
                // passwordless sign-in path, where no username is submitted first.
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $this->descriptorsFor($user),
            120_000,
        );

        $payload = $this->normalize($options);
        $this->rememberCeremony($session, $user, self::PURPOSE_REGISTER, $payload);

        return $payload;
    }

    /**
     * Validate the browser's attestation response and persist the credential.
     *
     * @param  array<string, mixed>  $payload  the JSON from navigator.credentials.create()
     *
     * @throws WebauthnException when the ceremony cannot be completed
     */
    public function completeRegistration(Session $session, User $user, array $payload, string $name): WebAuthnCredential
    {
        $options = $this->takeCeremony($session, $user, false);

        /** @var PublicKeyCredential $credential */
        $credential = $this->serializer()->denormalize($payload, PublicKeyCredential::class, 'json');
        $response = $credential->response;
        if (! $response instanceof AuthenticatorAttestationResponse) {
            throw new WebauthnException('Unexpected attestation response.');
        }

        $record = AuthenticatorAttestationResponseValidator::create(
            $this->ceremonyFactory()->creationCeremony(),
        )->check($response, $options, $this->rpId());

        $credentialId = $this->encode($record->publicKeyCredentialId);
        if (WebAuthnCredential::query()->where('credential_id', $credentialId)->exists()) {
            // The same authenticator credential cannot belong to two accounts; registering it
            // again would make a sign-in ambiguous about which account is being proved.
            throw new WebauthnException('This authenticator is already registered.');
        }

        return $user->passkeys()->create([
            'credential_id' => $credentialId,
            'public_key' => $this->encode($record->credentialPublicKey),
            'user_handle' => $this->encode($record->userHandle),
            'name' => $this->normalizeName($name) ?: 'Passkey',
            'attestation_type' => $record->attestationType,
            'aaguid' => $record->aaguid->toRfc4122(),
            'transports' => implode(',', $this->transports($record->transports)),
            'sign_count' => max(0, $record->counter),
            'backup_eligible' => $record->backupEligible,
            'backup_status' => $record->backupStatus,
            'uv_initialized' => $record->uvInitialized,
        ]);
    }

    /**
     * Start an authentication ceremony. With an account the challenge is scoped to that
     * account's credentials; without one the browser may offer any discoverable passkey and
     * the account is resolved from the returned user handle.
     *
     * @return array<string, mixed>
     */
    public function startAuthentication(Session $session, ?User $user): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            $this->rpId(),
            $user !== null ? $this->descriptorsFor($user) : [],
            // Passwordless sign-in (no account yet) is the only proof of identity, so the
            // authenticator must verify the person (PIN or biometric): a bare security key alone
            // must not open the console. With an account already proven by its password (second
            // factor, step-up confirmation) presence is enough, so verification stays preferred.
            $user === null
                ? PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED
                : PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            120_000,
        );

        $payload = $this->normalize($options);
        $this->rememberCeremony($session, $user, self::PURPOSE_AUTHENTICATE, $payload);

        return $payload;
    }

    /**
     * Resolve the account a discoverable passkey belongs to from the credential id and user
     * handle the authenticator returned, or null when either does not match a stored record.
     *
     * @param  array<string, mixed>  $payload
     */
    public function resolveCredential(array $payload): ?WebAuthnCredential
    {
        $rawId = $payload['rawId'] ?? $payload['id'] ?? null;
        if (! is_string($rawId) || $rawId === '') {
            return null;
        }

        try {
            $credentialId = $this->encode(Base64::decode($rawId));
        } catch (Throwable) {
            return null;
        }

        $record = WebAuthnCredential::query()->where('credential_id', $credentialId)->first();
        if ($record === null) {
            return null;
        }

        $userHandle = $payload['response']['userHandle'] ?? null;
        if (is_string($userHandle) && $userHandle !== '') {
            try {
                $presented = $this->encode(Base64::decode($userHandle));
            } catch (Throwable) {
                return null;
            }

            if (! hash_equals($record->user_handle, $presented)) {
                return null;
            }
        }

        return $record;
    }

    /**
     * Validate the browser's assertion and advance the stored counters.
     *
     * @param  array<string, mixed>  $payload  the JSON from navigator.credentials.get()
     *
     * @throws WebauthnException when the assertion cannot be verified
     */
    public function completeAuthentication(Session $session, WebAuthnCredential $credential, array $payload): WebAuthnCredential
    {
        $user = $credential->user;
        if (! $user instanceof User) {
            throw new WebauthnException('Unknown credential.');
        }

        $options = $this->takeCeremony($session, $user, true);

        /** @var PublicKeyCredential $publicKeyCredential */
        $publicKeyCredential = $this->serializer()->denormalize($payload, PublicKeyCredential::class, 'json');
        $response = $publicKeyCredential->response;
        if (! $response instanceof AuthenticatorAssertionResponse) {
            throw new WebauthnException('Unexpected assertion response.');
        }

        // The stored credential id is never trusted on its own: the raw id in the assertion
        // must be the record the account was resolved from.
        if (! hash_equals(Base64::decode($credential->credential_id), $publicKeyCredential->rawId)) {
            throw new WebauthnException('Credential mismatch.');
        }

        // Enforced here as well as by the validator, so the passwordless rule never depends on a
        // library default.
        if ($options instanceof PublicKeyCredentialRequestOptions
            && $options->userVerification === PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED
            && ! $response->authenticatorData->isUserVerified()) {
            throw new WebauthnException('User verification is required for passwordless sign-in.');
        }

        $updated = AuthenticatorAssertionResponseValidator::create(
            $this->ceremonyFactory()->requestCeremony(),
        )->check(
            $this->credentialRecord($credential),
            $response,
            $options,
            $this->rpId(),
            Base64::decode($credential->user_handle),
        );

        $credential->forceFill([
            'sign_count' => max(0, $updated->counter),
            'backup_status' => $updated->backupStatus ?? $credential->backup_status,
            'uv_initialized' => $updated->uvInitialized ?? $credential->uv_initialized,
            'last_used_at' => now(),
        ])->save();

        return $credential;
    }

    /**
     * The relying party's user handle for an account: opaque, stable per account, and never
     * the username or id, because authenticators display and keep it.
     */
    public function userHandle(User $user): string
    {
        return substr(hash_hmac(
            'sha256',
            'webauthn-user|'.$user->getAuthIdentifier(),
            (string) config('app.key'),
            true,
        ), 0, 32);
    }

    /**
     * @return list<PublicKeyCredentialDescriptor>
     */
    private function descriptorsFor(User $user): array
    {
        $descriptors = [];
        foreach ($user->passkeys()->orderBy('id')->get() as $registered) {
            $descriptors[] = PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                Base64::decode($registered->credential_id),
                $registered->transportList(),
            );
        }

        return $descriptors;
    }

    private function credentialRecord(WebAuthnCredential $credential): CredentialRecord
    {
        return CredentialRecord::create(
            Base64::decode($credential->credential_id),
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            $credential->transportList(),
            $credential->attestation_type,
            new EmptyTrustPath,
            Uuid::fromString($credential->aaguid),
            Base64::decode($credential->public_key),
            Base64::decode($credential->user_handle),
            max(0, (int) $credential->sign_count),
            null,
            $credential->backup_eligible,
            $credential->backup_status,
            $credential->uv_initialized,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function rememberCeremony(Session $session, ?User $user, string $purpose, array $options): void
    {
        $issuedAt = now()->getTimestamp();
        $session->put(self::SESSION_KEY, Crypt::encryptString(json_encode([
            'version' => self::CEREMONY_VERSION,
            'purpose' => $purpose,
            'user_id' => $user !== null ? (string) $user->getAuthIdentifier() : null,
            'credential_version' => $user !== null ? max(1, (int) $user->credential_version) : null,
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + $this->lifetimeSeconds(),
            'options' => $options,
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * Consume the ceremony marker and return the options the server issued. The marker is
     * single-use whether or not validation succeeds, so a captured response cannot be
     * replayed against the same challenge.
     */
    private function takeCeremony(Session $session, User $user, bool $allowUnbound): PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
    {
        $stored = $session->pull(self::SESSION_KEY);
        if (! is_string($stored)) {
            throw new WebauthnException('No passkey ceremony is in progress.');
        }

        try {
            $payload = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new WebauthnException('The passkey ceremony expired. Try again.');
        }

        if (! is_array($payload)) {
            throw new WebauthnException('The passkey ceremony is invalid.');
        }

        $purpose = $allowUnbound ? self::PURPOSE_AUTHENTICATE : self::PURPOSE_REGISTER;
        $boundUserId = $payload['user_id'] ?? null;
        $boundUserId = is_string($boundUserId) ? $boundUserId : null;
        $now = now()->getTimestamp();
        $credentialVersion = max(1, (int) $user->credential_version);

        $valid = ($payload['version'] ?? null) === self::CEREMONY_VERSION
            && ($payload['purpose'] ?? null) === $purpose
            && ($boundUserId === null
                ? $allowUnbound
                : hash_equals((string) $user->getAuthIdentifier(), $boundUserId))
            && ($boundUserId === null || ($payload['credential_version'] ?? null) === $credentialVersion)
            && is_int($payload['issued_at'] ?? null)
            && is_int($payload['expires_at'] ?? null)
            && $payload['issued_at'] <= $now
            && $payload['expires_at'] === $payload['issued_at'] + $this->lifetimeSeconds()
            && $payload['expires_at'] >= $now
            && is_array($payload['options'] ?? null);

        if (! $valid) {
            throw new WebauthnException('The passkey ceremony expired. Try again.');
        }

        // A payload that does not denormalise into the requested options class throws, so the
        // ceremony cannot continue with the wrong shape of challenge.
        if ($purpose === self::PURPOSE_REGISTER) {
            return $this->serializer()->denormalize(
                $payload['options'],
                PublicKeyCredentialCreationOptions::class,
                'json',
            );
        }

        return $this->serializer()->denormalize(
            $payload['options'],
            PublicKeyCredentialRequestOptions::class,
            'json',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): array
    {
        /** @var array<string, mixed> $normalized */
        $normalized = $this->serializer()->normalize($options, 'json');

        return $this->withoutNulls($normalized);
    }

    /**
     * Drop null members so the browser receives absent optional fields rather than nulls.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function withoutNulls(array $value): array
    {
        $result = [];
        foreach ($value as $key => $item) {
            if ($item === null) {
                continue;
            }

            $result[$key] = is_array($item) ? $this->withoutNulls($item) : $item;
        }

        return $result;
    }

    private function ceremonyFactory(): CeremonyStepManagerFactory
    {
        $origins = $this->allowedOrigins();
        if ($origins === []) {
            // Fail closed: an empty allowlist must never fall back to the request host.
            throw new WebauthnException('No passkey origins are configured.');
        }

        $factory = new CeremonyStepManagerFactory;
        $factory->setAttestationStatementSupportManager($this->attestations());
        $factory->setAllowedOrigins($origins);

        return $factory;
    }

    private function attestations(): AttestationStatementSupportManager
    {
        // Attestation is requested as "none", so no CA trust evaluation happens: a passkey's
        // authenticity rests on the origin and challenge binding, not on authenticator
        // provenance, which is the usual posture for self-hosted passwordless sign-in.
        return $this->attestations ??= new AttestationStatementSupportManager([
            new NoneAttestationStatementSupport,
        ]);
    }

    /**
     * The WebAuthn JSON (de)normaliser used for options and browser responses.
     *
     * The factory advertises only the generic serializer contract; the object it builds is a
     * Symfony Serializer, which is what provides normalize()/denormalize().
     */
    private function serializer(): NormalizerInterface&DenormalizerInterface
    {
        if ($this->serializer === null) {
            $created = (new WebauthnSerializerFactory($this->attestations()))->create();
            if (! $created instanceof NormalizerInterface || ! $created instanceof DenormalizerInterface) {
                throw new WebauthnException('The WebAuthn serializer is unavailable.');
            }

            $this->serializer = $created;
        }

        return $this->serializer;
    }

    private function lifetimeSeconds(): int
    {
        $configured = (int) config('webauthn.challenge_ttl_seconds', self::CEREMONY_LIFETIME_SECONDS);

        return min(900, max(60, $configured));
    }

    private function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    /**
     * @param  array<array-key, mixed>  $transports
     * @return list<string>
     */
    private function transports(array $transports): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $transport): string => strtolower(trim((string) $transport)), $transports),
            static fn (string $transport): bool => in_array($transport, self::TRANSPORTS, true),
        )));
    }

    /**
     * The operator-facing name of a passkey, with whitespace collapsed and the length capped.
     * Empty input stays empty so the caller decides whether a default applies.
     */
    public function normalizeName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        return mb_substr($name, 0, WebAuthnCredential::NAME_MAX_LENGTH);
    }
}
