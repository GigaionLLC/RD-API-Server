<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

/**
 * Short-lived proof that the signed-in operator re-confirmed their identity for a sensitive
 * change (creating an API key, editing a role, deleting an account, changing SSO wiring).
 *
 * A fresh sign-in is not enough for those actions: a stolen session, an unlocked laptop or a
 * forgotten browser tab would otherwise be able to make them. The operator has to prove a
 * factor again — password, authenticator code or passkey — and that proof is remembered for a
 * short window.
 *
 * The marker is encrypted and bound to the account and its credential version, so replacing the
 * password (or any other credential rotation that bumps the version) invalidates it. It is not
 * bound to the session id: every superseded marker would otherwise be discarded by an unrelated
 * session-id regeneration, and a marker that survives only by luck is a support burden rather
 * than a control.
 */
final class SensitiveActionConfirmation
{
    public const SESSION_KEY = 'auth.sensitive_action_confirmation';

    private const MARKER_VERSION = 2;

    /** How long one confirmation covers further sensitive actions (the brief's 10 minutes). */
    private const TIMEOUT_SECONDS = 600;

    /**
     * Record a fresh confirmation for this account.
     */
    public function mark(Session $session, User $user): void
    {
        $issuedAt = now()->getTimestamp();

        $session->put(self::SESSION_KEY, Crypt::encryptString(json_encode([
            'version' => self::MARKER_VERSION,
            'user_id' => (string) $user->getAuthIdentifier(),
            'credential_version' => max(1, (int) $user->credential_version),
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + $this->timeoutSeconds(),
            'nonce' => Str::random(40),
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * Whether the session holds a still-valid confirmation for exactly this account.
     */
    public function isConfirmed(Session $session, User $user): bool
    {
        return $this->payload($session, $user) !== null;
    }

    public function clear(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    public function timeoutSeconds(): int
    {
        return self::TIMEOUT_SECONDS;
    }

    public function windowLabel(): string
    {
        $minutes = intdiv(self::TIMEOUT_SECONDS, 60);

        return $minutes.' '.str('minute')->plural($minutes);
    }

    /**
     * @return array{version:int,user_id:string,credential_version:int,issued_at:int,expires_at:int,nonce:string}|null
     */
    private function payload(Session $session, User $user): ?array
    {
        $stored = $session->get(self::SESSION_KEY);
        if (! is_string($stored)) {
            $this->clear($session);

            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $this->clear($session);

            return null;
        }

        if (! is_array($decoded)
            || ($decoded['version'] ?? null) !== self::MARKER_VERSION
            || ! is_string($decoded['user_id'] ?? null)
            || ! is_int($decoded['credential_version'] ?? null)
            || ! is_int($decoded['issued_at'] ?? null)
            || ! is_int($decoded['expires_at'] ?? null)
            || ! is_string($decoded['nonce'] ?? null)) {
            $this->clear($session);

            return null;
        }

        $now = now()->getTimestamp();
        $valid = hash_equals((string) $user->getAuthIdentifier(), $decoded['user_id'])
            && $decoded['credential_version'] === max(1, (int) $user->credential_version)
            && $decoded['issued_at'] <= $now
            && $decoded['expires_at'] === $decoded['issued_at'] + $this->timeoutSeconds()
            && $decoded['expires_at'] >= $now
            && preg_match('/\A[A-Za-z0-9]{40}\z/', $decoded['nonce']) === 1;

        if (! $valid) {
            $this->clear($session);

            return null;
        }

        /** @var array{version:int,user_id:string,credential_version:int,issued_at:int,expires_at:int,nonce:string} $decoded */
        return $decoded;
    }
}
