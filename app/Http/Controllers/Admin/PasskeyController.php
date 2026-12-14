<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoginLog;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\LoginAttemptRecorder;
use App\Services\PasskeyService;
use App\Support\ConsoleSignIn;
use App\Support\LoginThrottle;
use App\Support\RecentAdminAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;
use Webauthn\Exception\WebauthnException;

/**
 * WebAuthn ceremonies and passkey management for the admin console.
 *
 * Two audiences share this controller: the guest sign-in endpoints (options + assertion,
 * unauthenticated) and the self-service management endpoints on the security page
 * (authenticated, and only inside the recent-sign-in window that guards every other change to
 * the account's second factor).
 *
 * Nothing here trusts a client-supplied credential id to select the account: a sign-in resolves
 * the account from the credential the authenticator actually signed for, validates the
 * signature against the stored public key, and only then applies the console-access rules.
 */
class PasskeyController extends Controller
{
    /** How many passkeys one account may register. */
    public const MAX_PASSKEYS = 10;

    /** Failed sign-in attempts allowed per source before the endpoint refuses to answer. */
    private const LOGIN_ATTEMPTS = 10;

    private const LOGIN_DECAY_SECONDS = 60;

    public function __construct(
        private readonly PasskeyService $passkeys,
        private readonly RecentAdminAuthentication $recentAuthentication,
        private readonly ConsoleSignIn $signIn,
        private readonly LoginAttemptRecorder $attempts,
    ) {}

    // --- Passwordless sign-in (guest) ----------------------------------------------------

    /**
     * Issue the challenge for a passwordless sign-in. No username is submitted: the browser
     * offers whichever discoverable passkey the account holder picks, and the account is
     * resolved from the returned user handle.
     */
    public function loginOptions(Request $request): JsonResponse
    {
        if (($refusal = $this->loginThrottled($request)) !== null) {
            return $refusal;
        }

        return response()->json(['options' => $this->passkeys->startAuthentication($request->session(), null)]);
    }

    /**
     * Verify the assertion and, if the account may sign in, complete the session exactly as a
     * password sign-in would: the same `login_logs` row, trusted-network exemption and
     * second-factor reset (App\Support\ConsoleSignIn), then the same destination.
     */
    public function login(Request $request): JsonResponse
    {
        $throttleKey = $this->loginThrottleKey($request);
        if (($refusal = $this->loginThrottled($request)) !== null) {
            $this->attempts->failureOnce($throttleKey, 60, $request, LoginLog::METHOD_PASSKEY, 'throttled', null, null);

            return $refusal;
        }

        $payload = $this->credentialPayload($request);
        if ($payload === null) {
            return $this->fail('Send the passkey response from your browser.', 422);
        }

        $credential = $this->passkeys->resolveCredential($payload);
        if ($credential === null) {
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);
            $this->attempts->failure($request, LoginLog::METHOD_PASSKEY, 'invalid_credentials', null, null);

            return $this->fail('That passkey is not registered for this console.');
        }

        try {
            $this->passkeys->completeAuthentication($request->session(), $credential, $payload);
        } catch (WebauthnException) {
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);
            $this->attempts->failure($request, LoginLog::METHOD_PASSKEY, 'invalid_credentials', null, null);

            return $this->fail('The passkey could not be verified. Try again.');
        } catch (Throwable $exception) {
            // A malformed or unsupported response is a failed attempt, not a server fault the
            // operator can act on; the log keeps the detail without echoing it to the browser.
            Log::warning('Passkey assertion failed', ['error' => $exception->getMessage()]);
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);
            $this->attempts->failure($request, LoginLog::METHOD_PASSKEY, 'invalid_credentials', null, null);

            return $this->fail('The passkey could not be verified. Try again.');
        }

        $user = $credential->user;
        if (! $user instanceof User) {
            return $this->fail('That passkey is not registered for this console.');
        }

        // The per-account ceiling the password path applies (LoginThrottle) counts this attempt
        // too: a passkey sign-in is not a way around a lockout.
        if (LoginThrottle::accountLocked((string) $user->username, $request->ip())) {
            $seconds = LoginThrottle::accountAvailableIn((string) $user->username);
            $this->attempts->failureOnce(
                Str::lower((string) $user->username).'|'.LoginThrottle::ipBucket($request->ip()),
                $seconds,
                $request,
                LoginLog::METHOD_PASSKEY,
                'account_locked',
                (int) $user->id,
                $user->username,
            );

            return $this->fail("Too many sign-in attempts. Try again in {$seconds} seconds.", 429);
        }

        // The credential is proven at this point, so naming the account state tells an attacker
        // nothing they could not already learn by owning the authenticator.
        $refusal = $this->signIn->refusalMessage($user);
        if ($refusal !== null) {
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);
            $this->attempts->failure($request, LoginLog::METHOD_PASSKEY, 'refused', (int) $user->id, $user->username);

            return $this->fail($refusal);
        }

        // A completed sign-in resets the account's failure counters, like the password path.
        LoginThrottle::clearAccount((string) $user->username);

        $redirect = $this->signIn->complete($request, $user, false, ConsoleSignIn::METHOD_PASSKEY);
        RateLimiter::clear($throttleKey);

        return response()->json(['redirect' => $redirect->getTargetUrl()]);
    }

    // --- Management (authenticated) -------------------------------------------------------

    /**
     * Start registering a new passkey for the signed-in account.
     */
    public function registrationOptions(Request $request): JsonResponse
    {
        if (($refusal = $this->managementRefusal($request)) !== null) {
            return $refusal;
        }

        if ($this->registrationCapReached($request)) {
            return $this->capReached();
        }

        return response()->json([
            'options' => $this->passkeys->startRegistration($request->session(), $this->actor($request)),
        ]);
    }

    /**
     * Finish registration: validate the attestation and store the credential's public key.
     */
    public function store(Request $request): JsonResponse
    {
        if (($refusal = $this->managementRefusal($request)) !== null) {
            return $refusal;
        }

        if ($this->registrationCapReached($request)) {
            return $this->capReached();
        }

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:'.WebAuthnCredential::NAME_MAX_LENGTH],
        ]);

        $payload = $this->credentialPayload($request);
        if ($payload === null) {
            return $this->fail('Send the passkey response from your browser.', 422);
        }

        try {
            $this->passkeys->completeRegistration(
                $request->session(),
                $this->actor($request),
                $payload,
                (string) ($data['name'] ?? ''),
            );
        } catch (WebauthnException $exception) {
            return $this->fail($this->registrationMessage($exception->getMessage()));
        } catch (Throwable $exception) {
            Log::warning('Passkey registration failed', ['error' => $exception->getMessage()]);

            return $this->fail('The passkey could not be registered. Try again.');
        }

        $request->session()->flash('status', 'Passkey added.');

        return response()->json(['redirect' => route('admin.2fa.show')]);
    }

    /**
     * Rename a passkey the signed-in account owns.
     */
    public function update(Request $request, int $passkey): JsonResponse
    {
        if (($refusal = $this->managementRefusal($request)) !== null) {
            return $refusal;
        }

        $credential = $this->ownedCredential($request, $passkey);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.WebAuthnCredential::NAME_MAX_LENGTH],
        ]);

        $name = $this->passkeys->normalizeName((string) $data['name']);
        if ($name === '') {
            return $this->fail('Give the passkey a name.');
        }

        $credential->forceFill(['name' => $name])->save();
        $request->session()->flash('status', 'Passkey renamed.');

        return response()->json(['redirect' => route('admin.2fa.show')]);
    }

    /**
     * Remove a passkey the signed-in account owns.
     */
    public function destroy(Request $request, int $passkey): JsonResponse
    {
        if (($refusal = $this->managementRefusal($request)) !== null) {
            return $refusal;
        }

        $this->ownedCredential($request, $passkey)->delete();
        $request->session()->flash('status', 'Passkey removed.');

        return response()->json(['redirect' => route('admin.2fa.show')]);
    }

    // --- Internals ------------------------------------------------------------------------

    /**
     * Gates shared by every management mutation: the same recent-sign-in window the TOTP
     * controls use, and an account that can actually hold a usable passkey.
     *
     * Registration is refused for SSO-only accounts on purpose: `force_sso` says the identity
     * provider is the only way in, and a passkey that could never be used is a trap.
     */
    private function managementRefusal(Request $request): ?JsonResponse
    {
        $user = $this->actor($request);

        if (! $this->recentAuthentication->isValid($request->session(), $user)) {
            return response()->json([
                'error' => 'Sign in again to manage passkeys.',
                'redirect' => route('admin.2fa.show'),
            ], 423);
        }

        if ($user->force_sso) {
            return $this->fail('This account must sign in via SSO and cannot register a passkey.', 403);
        }

        return null;
    }

    /**
     * The per-account cap, applied to registration only: an account at the limit must still be
     * able to rename and remove its existing passkeys.
     */
    private function registrationCapReached(Request $request): bool
    {
        return $this->actor($request)->passkeys()->count() >= self::MAX_PASSKEYS;
    }

    private function ownedCredential(Request $request, int $passkey): WebAuthnCredential
    {
        // Never bind the route to the model: a credential id from another account must look
        // exactly like one that does not exist.
        $credential = $this->actor($request)->passkeys()->whereKey($passkey)->first();

        abort_if($credential === null, 404);

        return $credential;
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * The browser's credential JSON, either as the whole body or under a `credential` key.
     *
     * @return array<string, mixed>|null
     */
    private function credentialPayload(Request $request): ?array
    {
        $payload = $request->input('credential');
        $payload = is_array($payload) ? $payload : $request->json()->all();

        if ($payload === []) {
            return null;
        }

        foreach (['id', 'rawId', 'type', 'response'] as $field) {
            if (! array_key_exists($field, $payload)) {
                return null;
            }
        }

        return is_array($payload['response']) ? $payload : null;
    }

    private function registrationMessage(string $reason): string
    {
        // Only the two refusals this controller raises itself are repeated verbatim; anything
        // from the library is summarised, because its messages describe internals.
        return $reason === 'This authenticator is already registered.'
            ? 'That authenticator is already registered — use a different one.'
            : 'The passkey could not be registered. Try again.';
    }

    private function loginThrottled(Request $request): ?JsonResponse
    {
        $key = $this->loginThrottleKey($request);
        if (! RateLimiter::tooManyAttempts($key, self::LOGIN_ATTEMPTS)) {
            return null;
        }

        return response()->json([
            'error' => 'Too many passkey attempts. Try again in '
                .RateLimiter::availableIn($key).' seconds.',
        ], 429);
    }

    private function loginThrottleKey(Request $request): string
    {
        return 'passkey-login:'.LoginThrottle::ipBucket($request->ip());
    }

    private function capReached(): JsonResponse
    {
        return $this->fail('Remove a passkey before adding another (limit '.self::MAX_PASSKEYS.').');
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
