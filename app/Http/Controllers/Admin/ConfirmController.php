<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\AccountCredentialService;
use App\Services\LocalPasswordHashService;
use App\Services\PasskeyService;
use App\Services\TwoFactorService;
use App\Support\LoginThrottle;
use App\Support\SensitiveActionConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webauthn\Exception\WebauthnException;

/**
 * The confirmation step in front of sensitive console changes.
 *
 * The operator proves one factor again — password, authenticator code (or recovery code), or a
 * passkey — and the answer is remembered for a short window. The page also offers the blunt
 * fallback that already existed for two-factor management: sign out and sign in again, which is
 * the only option for accounts that have neither a local password nor a second factor.
 */
class ConfirmController extends Controller
{
    /** Attempts allowed per account and source before the window closes. */
    private const ATTEMPTS = 5;

    private const ATTEMPT_DECAY_SECONDS = 300;

    public function __construct(
        private readonly SensitiveActionConfirmation $confirmation,
        private readonly AccountCredentialService $credentials,
        private readonly LocalPasswordHashService $passwordHashes,
        private readonly TwoFactorService $twoFactor,
        private readonly PasskeyService $passkeys,
    ) {}

    public function show(Request $request): Response
    {
        $user = $this->actor($request);

        return response()->view('admin.confirm.show', [
            // A linked LDAP/SSO identity has no local password, so offering the field would only
            // ever produce "wrong password".
            'canUsePassword' => $this->credentials->supportsLocalPassword($user),
            'hasTotp' => $user->hasActiveTotp(),
            'passkeys' => $user->passkeys()->orderByDesc('last_used_at')->orderBy('id')->get(),
            'window' => $this->confirmation->windowLabel(),
        ])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Complete the confirmation with the password or an authenticator/recovery code.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->actor($request);

        $request->validate([
            'method' => ['required', 'string', 'in:password,totp'],
            'password' => ['exclude_unless:method,password', 'required', 'string', 'max:255'],
            'code' => ['exclude_unless:method,totp', 'required', 'string', 'max:32'],
        ]);

        $throttleKey = $this->throttleKey($request, $user);
        if (RateLimiter::tooManyAttempts($throttleKey, self::ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors([
                'password' => "Too many confirmation attempts. Try again in {$seconds} seconds.",
            ]);
        }

        $verified = $request->input('method') === 'password'
            ? $this->verifyPassword($user, (string) $request->input('password'))
            : $this->verifyCode($user, (string) $request->input('code'));

        if (! $verified) {
            RateLimiter::hit($throttleKey, self::ATTEMPT_DECAY_SECONDS);

            return back()->withErrors([
                'password' => $request->input('method') === 'password'
                    ? 'That password is not correct.'
                    : 'That code is incorrect or expired.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $this->confirmation->mark($request->session(), $user);

        return redirect()->intended(route('admin.dashboard'));
    }

    /**
     * Issue the assertion challenge for confirming with a passkey.
     */
    public function passkeyOptions(Request $request): JsonResponse
    {
        $user = $this->actor($request);

        if ($user->passkeys()->doesntExist()) {
            return response()->json(['error' => 'This account has no passkey registered.'], 422);
        }

        if (($refusal = $this->throttled($request, $user)) !== null) {
            return $refusal;
        }

        return response()->json(['options' => $this->passkeys->startAuthentication($request->session(), $user)]);
    }

    /**
     * Verify the assertion and remember the confirmation.
     */
    public function passkey(Request $request): JsonResponse
    {
        $user = $this->actor($request);

        if (($refusal = $this->throttled($request, $user)) !== null) {
            return $refusal;
        }

        $payload = $request->input('credential');
        if (! is_array($payload) || ! isset($payload['response']) || ! is_array($payload['response'])) {
            return response()->json(['error' => 'Send the passkey response from your browser.'], 422);
        }

        // Only this account's own credentials may complete the ceremony: a passkey belonging to
        // another operator is not proof about this one.
        $resolved = $this->passkeys->resolveCredential($payload);
        $credential = $resolved === null
            ? null
            : $user->passkeys()->whereKey($resolved->getKey())->first();

        if (! $credential instanceof WebAuthnCredential) {
            return response()->json(['error' => 'That passkey is not registered for this account.'], 422);
        }

        try {
            $this->passkeys->completeAuthentication($request->session(), $credential, $payload);
        } catch (WebauthnException) {
            RateLimiter::hit($this->throttleKey($request, $user), self::ATTEMPT_DECAY_SECONDS);

            return response()->json(['error' => 'The passkey could not be verified. Try again.'], 422);
        } catch (Throwable $exception) {
            Log::warning('Passkey confirmation failed', ['error' => $exception->getMessage()]);
            RateLimiter::hit($this->throttleKey($request, $user), self::ATTEMPT_DECAY_SECONDS);

            return response()->json(['error' => 'The passkey could not be verified. Try again.'], 422);
        }

        RateLimiter::clear($this->throttleKey($request, $user));
        $this->confirmation->mark($request->session(), $user);

        return response()->json(['redirect' => redirect()->intended(route('admin.dashboard'))->getTargetUrl()]);
    }

    private function verifyPassword(User $user, string $password): bool
    {
        if (! $this->credentials->supportsLocalPassword($user)) {
            return false;
        }

        $stored = (string) $user->getAuthPassword();
        if ($stored === '' || ! Hash::check($password, $stored)) {
            return false;
        }

        // A verified legacy hash is upgraded here exactly as it is on the sign-in path.
        return $this->passwordHashes->upgradeIfNeeded($user, $password);
    }

    private function verifyCode(User $user, string $code): bool
    {
        if (! $user->hasActiveTotp()) {
            return false;
        }

        return $this->twoFactor->verifyTotp($user, $code)
            || $this->twoFactor->verifyRecoveryCode($user, $code);
    }

    private function throttled(Request $request, User $user): ?JsonResponse
    {
        $key = $this->throttleKey($request, $user);
        if (! RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            return null;
        }

        return response()->json([
            'error' => 'Too many confirmation attempts. Try again in '
                .RateLimiter::availableIn($key).' seconds.',
        ], 429);
    }

    private function throttleKey(Request $request, User $user): string
    {
        return 'sensitive-confirm:'.$user->getAuthIdentifier().'|'.LoginThrottle::ipBucket($request->ip());
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
