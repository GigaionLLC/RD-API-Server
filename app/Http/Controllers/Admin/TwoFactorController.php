<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\PasskeyService;
use App\Services\TwoFactorService;
use App\Support\ConsoleSignIn;
use App\Support\RecentAdminAuthentication;
use App\Support\TotpSecretFormat;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use JsonException;
use Throwable;
use Webauthn\Exception\WebauthnException;

/**
 * TOTP two-factor authentication for the admin console. Reuses the same secret/columns as
 * the client login 2FA (TwoFactorService), so enabling it here also protects this account's
 * client login. The post-password challenge step (challenge/verifyChallenge) runs while the
 * user is NOT yet authenticated — it is gated by a one-time session marker, not `auth`.
 */
class TwoFactorController extends Controller
{
    /** Session key carrying the candidate secret during enrollment. */
    private const SETUP_KEY = '2fa.setup_secret';

    private const SETUP_VERSION = 1;

    /** Session keys carrying the deferred login between password and the second factor. */
    private const PENDING_USER = '2fa.user';

    private const PENDING_REMEMBER = '2fa.remember';

    private const PENDING_PASSWORD = '2fa.password_fingerprint';

    private const PENDING_EXPIRES_AT = '2fa.expires_at';

    /** Which second factor the deferred login is waiting for: totp (default) or email. */
    private const PENDING_METHOD = '2fa.method';

    /** Email challenge binding: the opaque challenge secret and this browser's pseudo device. */
    private const PENDING_EMAIL_SECRET = '2fa.email_secret';

    private const PENDING_EMAIL_DEVICE = '2fa.email_device';

    /** RustDesk-id slot used for console email challenges (they have no client device). */
    private const CONSOLE_CHALLENGE_ID = 'admin-console';

    private const METHOD_TOTP = 'totp';

    private const METHOD_EMAIL = 'email';

    private const CHALLENGE_LIFETIME_SECONDS = 300;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly RecentAdminAuthentication $recentAuthentication,
        private readonly PasskeyService $passkeys,
        private readonly ConsoleSignIn $signIn,
    ) {}

    // --- Self-service management (authenticated) ----------------------------------------

    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $recentlyAuthenticated = $this->recentAuthentication->isValid($request->session(), $user);
        $factorRecentlyVerified = $recentlyAuthenticated
            && $this->recentAuthentication->factorWasVerified($request->session(), $user);
        if (! $recentlyAuthenticated || $user->two_factor_enabled) {
            $request->session()->forget(self::SETUP_KEY);
        }

        $setupSecret = $recentlyAuthenticated && ! $user->two_factor_enabled
            ? $this->setupSecret($request, $user)
            : null;
        $uri = $setupSecret !== null
            ? $this->twoFactor->provisioningUri($setupSecret, (string) $user->username)
            : null;

        // Retire plaintext recovery-code flash data created by older releases. New codes are
        // rendered once in a no-store response and never persisted in the session.
        $request->session()->forget('2fa.recovery_codes');

        return response()->view('admin.two_factor.show', [
            'enabled' => (bool) $user->two_factor_enabled,
            'setupSecret' => $setupSecret,
            'setupUri' => $uri,
            'recoveryCodes' => null,
            'recentlyAuthenticated' => $recentlyAuthenticated,
            'factorRecentlyVerified' => $factorRecentlyVerified,
            'recentAuthenticationWindow' => $this->recentAuthenticationWindow(),
        ] + $this->passkeyViewData($user))->withHeaders(self::sensitiveResponseHeaders());
    }

    public function enable(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->two_factor_enabled) {
            $request->session()->forget(self::SETUP_KEY);

            return redirect()->route('admin.2fa.show');
        }

        $nonce = $this->recentAuthentication->nonce($request->session(), $user);
        if ($nonce === null) {
            $request->session()->forget(self::SETUP_KEY);

            return $this->recentAuthenticationRequired();
        }

        $createdAt = now()->getTimestamp();
        $payload = json_encode([
            'version' => self::SETUP_VERSION,
            'user_id' => (string) $user->getAuthIdentifier(),
            'credential_version' => max(1, (int) $user->credential_version),
            'authentication_nonce' => $nonce,
            'created_at' => $createdAt,
            'expires_at' => $createdAt + $this->recentAuthentication->timeoutSeconds(),
            'secret' => $this->twoFactor->generateSecret(),
        ], JSON_THROW_ON_ERROR);

        // The candidate only becomes the user's secret after a valid code confirms it. Encrypt
        // the complete account-bound state because database sessions are not encrypted globally.
        $request->session()->put(self::SETUP_KEY, Crypt::encryptString($payload));

        return redirect()->route('admin.2fa.show');
    }

    public function confirm(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->recentAuthentication->isValid($request->session(), $user)) {
            $request->session()->forget(self::SETUP_KEY);

            return $this->recentAuthenticationRequired();
        }

        $request->validate(['code' => ['required', 'string', 'max:32']]);

        $secret = $this->setupSecret($request, $user);
        if ($secret === null) {
            return redirect()->route('admin.2fa.show')
                ->with('warning', 'Two-factor setup expired or no longer matches this account. Restart setup to continue.');
        }

        $throttleKey = $this->managementThrottleKey('confirm', $user, $request);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors(['code' => "Too many setup attempts. Try again in {$seconds} seconds."]);
        }

        if (! $this->twoFactor->verifyCode($secret, (string) $request->input('code'))) {
            RateLimiter::hit($throttleKey, 60);

            return back()->withErrors(['code' => 'That code is incorrect or expired. Try again.']);
        }

        RateLimiter::clear($throttleKey);

        /** @var array{status:string,recovery?:list<string>} $outcome */
        $outcome = DB::transaction(function () use ($request, $user, $secret): array {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if (! $this->recentAuthentication->isValid($request->session(), $locked)) {
                return ['status' => 'stale'];
            }

            if ($locked->two_factor_enabled) {
                return ['status' => 'already_enabled'];
            }

            $recovery = $this->twoFactor->generateRecoveryCodes();
            $locked->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_enabled' => true,
                'two_factor_confirmed_at' => now(),
                'two_factor_recovery_codes' => $this->twoFactor->protectRecoveryCodes($recovery),
                'login_verify' => User::LOGIN_VERIFY_TOTP,
            ])->save();

            return ['status' => 'enabled', 'recovery' => $recovery];
        });

        if ($outcome['status'] === 'stale') {
            $request->session()->forget(self::SETUP_KEY);

            return $this->recentAuthenticationRequired();
        }

        if ($outcome['status'] === 'already_enabled') {
            $request->session()->forget(self::SETUP_KEY);

            return redirect()->route('admin.2fa.show')
                ->with('status', 'Two-factor authentication is already enabled.');
        }

        /** @var list<string> $recovery */
        $recovery = $outcome['recovery'];

        $request->session()->forget([self::SETUP_KEY, '2fa.recovery_codes']);
        $this->recentAuthentication->clear($request->session());

        // Surface plaintext recovery codes exactly once without writing them to the database
        // session or allowing a browser/proxy cache to retain the response.
        return response()->view('admin.two_factor.show', [
            'enabled' => true,
            'setupSecret' => null,
            'setupUri' => null,
            'recoveryCodes' => $recovery,
            'recentlyAuthenticated' => false,
            'factorRecentlyVerified' => false,
            'recentAuthenticationWindow' => $this->recentAuthenticationWindow(),
        ] + $this->passkeyViewData($this->actor($request)))->withHeaders(self::sensitiveResponseHeaders());
    }

    public function disable(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->recentAuthentication->isValid($request->session(), $user)) {
            return $this->recentAuthenticationRequired();
        }

        $factorRecentlyVerified = $this->recentAuthentication
            ->factorWasVerified($request->session(), $user);
        $request->validate([
            'code' => [$factorRecentlyVerified ? 'nullable' : 'required', 'string', 'max:32'],
        ]);

        $throttleKey = $this->managementThrottleKey('disable', $user, $request);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors(['code' => "Too many removal attempts. Try again in {$seconds} seconds."]);
        }

        $code = (string) $request->input('code');
        $outcome = DB::transaction(function () use ($request, $user, $code): string {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());

            if (! $this->recentAuthentication->isValid($request->session(), $locked)) {
                return 'stale';
            }

            if (! $locked->two_factor_enabled) {
                return 'already_disabled';
            }

            $validCode = $this->recentAuthentication
                ->factorWasVerified($request->session(), $locked)
                || $this->twoFactor->verifyTotp($locked, $code)
                || $this->twoFactor->verifyRecoveryCode($locked, $code);
            if (! $validCode) {
                return 'invalid';
            }

            $locked->forceFill([
                'two_factor_secret' => null,
                'two_factor_enabled' => false,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
                'login_verify' => User::LOGIN_VERIFY_OFF,
            ])->save();

            return 'disabled';
        });

        if ($outcome === 'invalid') {
            RateLimiter::hit($throttleKey, 60);

            return back()->withErrors(['code' => 'That authenticator or recovery code is invalid.']);
        }

        if ($outcome === 'stale') {
            return $this->recentAuthenticationRequired();
        }

        RateLimiter::clear($throttleKey);

        $request->session()->forget(self::SETUP_KEY);
        if ($outcome === 'already_disabled') {
            return redirect()->route('admin.2fa.show');
        }

        $this->recentAuthentication->clear($request->session());

        return redirect()->route('admin.2fa.show')->with('status', 'Two-factor authentication disabled.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SETUP_KEY);

        return redirect()->route('admin.2fa.show')->with('status', 'Two-factor setup cancelled.');
    }

    public function reauthenticate(Request $request): RedirectResponse
    {
        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('url.intended', route('admin.2fa.show'));

        return redirect()->route('admin.login')
            ->with('status', 'Complete your normal sign-in to change two-factor authentication.');
    }

    // --- Post-password challenge (NOT authenticated; session-marker gated) ---------------

    public function challenge(Request $request): View|RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('admin.login');
        }

        $method = $request->session()->get(self::PENDING_METHOD, self::METHOD_TOTP);

        return view('admin.two_factor.challenge', [
            'method' => $method,
            // A registered passkey is an alternative second factor to the code. It is not
            // offered for the email-verification method: that account asked for its address to
            // be the factor. The sign-in still needs the password that was already accepted.
            'passkeyCount' => $method === self::METHOD_TOTP ? $user->passkeys()->count() : 0,
        ]);
    }

    /**
     * Issue the assertion challenge for the pending sign-in's passkey second factor.
     */
    public function challengePasskeyOptions(Request $request): JsonResponse
    {
        $user = $this->pendingUser($request);
        if (! $user instanceof User || ! $this->passkeySecondFactorAvailable($request, $user)) {
            return response()->json(['error' => 'Your sign-in expired. Sign in again to use a passkey.'], 401);
        }

        return response()->json(['options' => $this->passkeys->startAuthentication($request->session(), $user)]);
    }

    /**
     * Verify the assertion and finish the deferred sign-in.
     */
    public function challengePasskey(Request $request): JsonResponse
    {
        $user = $this->pendingUser($request);
        if (! $user instanceof User || ! $this->passkeySecondFactorAvailable($request, $user)) {
            return response()->json(['error' => 'Your sign-in expired. Sign in again to use a passkey.'], 401);
        }

        $payload = $request->input('credential');
        if (! is_array($payload) || ! isset($payload['response']) || ! is_array($payload['response'])) {
            return response()->json(['error' => 'Send the passkey response from your browser.'], 422);
        }

        $throttleKey = '2fa-challenge:'.$user->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            self::clearPendingChallenge($request);

            return response()->json([
                'error' => "Too many two-factor attempts. Try again in {$seconds} seconds.",
            ], 429);
        }

        // The account the assertion resolved to must be the account this sign-in is waiting
        // for: a passkey on any other account says nothing about this pending sign-in.
        $resolved = $this->passkeys->resolveCredential($payload);
        $credential = $resolved === null
            ? null
            : $user->passkeys()->whereKey($resolved->getKey())->first();

        if (! $credential instanceof WebAuthnCredential) {
            RateLimiter::hit($throttleKey);

            return response()->json(['error' => 'That passkey is not registered for this account.'], 422);
        }

        try {
            $this->passkeys->completeAuthentication($request->session(), $credential, $payload);
        } catch (WebauthnException) {
            RateLimiter::hit($throttleKey);
            self::clearPendingChallenge($request);

            return response()->json([
                'error' => 'The passkey could not be verified. Sign in again to retry.',
            ], 422);
        } catch (Throwable $exception) {
            Log::warning('Console passkey second factor failed', ['error' => $exception->getMessage()]);
            RateLimiter::hit($throttleKey);
            self::clearPendingChallenge($request);

            return response()->json([
                'error' => 'The passkey could not be verified. Sign in again to retry.',
            ], 422);
        }

        RateLimiter::clear($throttleKey);
        $remember = (bool) $request->session()->get(self::PENDING_REMEMBER, false);
        self::clearPendingChallenge($request);

        $redirect = $this->signIn->complete($request, $user, $remember, ConsoleSignIn::METHOD_PASSWORD);

        return response()->json(['redirect' => $redirect->getTargetUrl()]);
    }

    public function verifyChallenge(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), ['code' => ['required', 'string']]);
        if ($validator->fails()) {
            self::clearPendingChallenge($request);

            return redirect()->route('admin.login')->withErrors($validator);
        }

        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('admin.login');
        }

        $throttleKey = '2fa-challenge:'.$user->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            self::clearPendingChallenge($request);

            return redirect()->route('admin.login')
                ->withErrors(['username' => "Too many two-factor attempts. Try again in {$seconds} seconds."]);
        }

        $code = (string) $request->input('code');
        if ($request->session()->get(self::PENDING_METHOD) === self::METHOD_EMAIL) {
            $ok = $this->twoFactor->verifyEmailCode(
                $user,
                self::CONSOLE_CHALLENGE_ID,
                (string) $request->session()->get(self::PENDING_EMAIL_DEVICE, ''),
                (string) $request->session()->get(self::PENDING_EMAIL_SECRET, ''),
                $code,
            );
        } else {
            $ok = $this->twoFactor->verifyTotp($user, $code);
            if (! $ok) {
                $ok = $this->twoFactor->verifyRecoveryCode($user, $code);
            }
        }

        if (! $ok) {
            RateLimiter::hit($throttleKey);
            self::clearPendingChallenge($request);

            return redirect()->route('admin.login')
                ->withErrors(['code' => 'Invalid authentication code. Sign in again to retry.']);
        }

        RateLimiter::clear($throttleKey);

        $remember = (bool) $request->session()->get(self::PENDING_REMEMBER, false);
        self::clearPendingChallenge($request);

        // One funnel completes every console sign-in, so the login-log row and the credential
        // marker cannot drift between the password, code and passkey paths.
        $redirect = $this->signIn->complete($request, $user, $remember, ConsoleSignIn::METHOD_PASSWORD);

        // The exact TOTP enrollment that was just proved is carried into the session, so the
        // security page can skip a second code prompt when it is disabled in the same sign-in.
        $this->recentAuthentication->noteFactorVerification($request->session(), $user);

        return $redirect;
    }

    /**
     * Called by Admin\AuthController after a correct password to defer login until the second
     * factor is supplied. Logs the just-authenticated user back out and stashes the pending
     * login in the session.
     */
    public static function startChallenge(Request $request, User $user, bool $remember): RedirectResponse
    {
        Auth::logout();
        $request->session()->regenerate();
        self::clearPendingChallenge($request);
        $request->session()->put([
            self::PENDING_USER => $user->getAuthIdentifier(),
            self::PENDING_REMEMBER => $remember,
            self::PENDING_PASSWORD => self::passwordFingerprint($user),
            self::PENDING_EXPIRES_AT => now()->getTimestamp() + self::CHALLENGE_LIFETIME_SECONDS,
        ]);

        return redirect()->route('admin.2fa.challenge');
    }

    /**
     * Called by Admin\AuthController after a correct password for an account whose login
     * verification is "email": the console honours it the same way the client API does. A code
     * is mailed and the login is deferred exactly like the TOTP challenge. If the code cannot be
     * sent the sign-in fails closed.
     */
    public static function startEmailChallenge(Request $request, User $user, bool $remember): RedirectResponse
    {
        Auth::logout();
        $request->session()->regenerate();
        self::clearPendingChallenge($request);

        if (trim((string) $user->email) === '') {
            return redirect()->route('admin.login')
                ->withErrors(['username' => 'Email verification is required for this account, but it has no email address. Ask an administrator to fix the account.']);
        }

        $device = Str::random(40);
        $challenge = app(TwoFactorService::class)->issueEmailCode($user, $device, self::CONSOLE_CHALLENGE_ID);

        try {
            Mail::raw(
                "Your RD-API-Server console verification code is: {$challenge['code']}\n\nIt expires in 5 minutes. If you did not just sign in to the admin console, change your password.",
                function ($message) use ($user): void {
                    $message->to($user->email)->subject('RD-API-Server console verification code');
                }
            );
        } catch (Throwable $e) {
            Log::warning('Console email verification code could not be sent', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('admin.login')
                ->withErrors(['username' => 'The verification email could not be sent. Check the mail settings or contact an administrator.']);
        }

        $request->session()->put([
            self::PENDING_USER => $user->getAuthIdentifier(),
            self::PENDING_REMEMBER => $remember,
            self::PENDING_PASSWORD => self::passwordFingerprint($user),
            self::PENDING_EXPIRES_AT => now()->getTimestamp() + self::CHALLENGE_LIFETIME_SECONDS,
            self::PENDING_METHOD => self::METHOD_EMAIL,
            self::PENDING_EMAIL_SECRET => $challenge['secret'],
            self::PENDING_EMAIL_DEVICE => $device,
        ]);

        return redirect()->route('admin.2fa.challenge');
    }

    /**
     * Whether the pending sign-in may be completed with a passkey instead of a code: the
     * deferred factor must be the authenticator-app method and the account must have at least
     * one passkey to offer.
     */
    private function passkeySecondFactorAvailable(Request $request, User $user): bool
    {
        return $request->session()->get(self::PENDING_METHOD, self::METHOD_TOTP) === self::METHOD_TOTP
            && $user->passkeys()->exists();
    }

    /**
     * Resolve a still-valid deferred login. The HMAC deliberately binds the challenge to the
     * password hash and credential version accepted during primary authentication without
     * storing either value in the session. Password replacement or explicit credential
     * revocation therefore makes the pending challenge unusable.
     */
    private function pendingUser(Request $request): ?User
    {
        $userId = $request->session()->get(self::PENDING_USER);
        $fingerprint = $request->session()->get(self::PENDING_PASSWORD);
        $expiresAt = $request->session()->get(self::PENDING_EXPIRES_AT);

        $method = $request->session()->get(self::PENDING_METHOD, self::METHOD_TOTP);

        $user = is_scalar($userId) ? User::find($userId) : null;
        $factorStillRequired = $user instanceof User && ($method === self::METHOD_EMAIL
            ? $user->login_verify === User::LOGIN_VERIFY_EMAIL && trim((string) $user->email) !== ''
            : $user->two_factor_enabled
                && is_string($user->two_factor_secret)
                && $user->two_factor_secret !== '');
        $valid = $user instanceof User
            && is_string($fingerprint)
            && is_numeric($expiresAt)
            && (int) $expiresAt > now()->getTimestamp()
            && $user->isActive()
            && ($user->is_admin || $user->adminRoles()->exists())
            && $factorStillRequired
            && hash_equals(self::passwordFingerprint($user), $fingerprint);

        if (! $valid) {
            self::clearPendingChallenge($request);

            return null;
        }

        return $user;
    }

    private static function passwordFingerprint(User $user): string
    {
        return hash_hmac(
            'sha256',
            $user->getAuthIdentifier().'|'.max(1, (int) $user->credential_version).'|'.$user->getAuthPassword(),
            (string) config('app.key'),
        );
    }

    private static function clearPendingChallenge(Request $request): void
    {
        $request->session()->forget([
            self::PENDING_USER,
            self::PENDING_REMEMBER,
            self::PENDING_PASSWORD,
            self::PENDING_EXPIRES_AT,
            self::PENDING_METHOD,
            self::PENDING_EMAIL_SECRET,
            self::PENDING_EMAIL_DEVICE,
        ]);
    }

    /**
     * Decrypt and validate the account-, credential-, authentication-, and time-bound candidate
     * enrollment state. Unbound state from an older release is intentionally discarded.
     */
    private function setupSecret(Request $request, User $user): ?string
    {
        $stored = $request->session()->get(self::SETUP_KEY);
        if (! is_string($stored)) {
            $request->session()->forget(self::SETUP_KEY);

            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $request->session()->forget(self::SETUP_KEY);

            return null;
        }

        $authenticationNonce = $this->recentAuthentication->nonce($request->session(), $user);
        $now = now()->getTimestamp();
        $valid = is_array($decoded)
            && ($decoded['version'] ?? null) === self::SETUP_VERSION
            && is_string($decoded['user_id'] ?? null)
            && hash_equals((string) $user->getAuthIdentifier(), $decoded['user_id'])
            && ($decoded['credential_version'] ?? null) === max(1, (int) $user->credential_version)
            && is_string($decoded['authentication_nonce'] ?? null)
            && is_string($authenticationNonce)
            && hash_equals($authenticationNonce, $decoded['authentication_nonce'])
            && is_int($decoded['created_at'] ?? null)
            && $decoded['created_at'] <= $now
            && is_int($decoded['expires_at'] ?? null)
            && $decoded['expires_at'] === $decoded['created_at'] + $this->recentAuthentication->timeoutSeconds()
            && $decoded['expires_at'] >= $now
            && is_string($decoded['secret'] ?? null)
            && TotpSecretFormat::isValid($decoded['secret']);

        if (! $valid) {
            $request->session()->forget(self::SETUP_KEY);

            return null;
        }

        return $decoded['secret'];
    }

    /**
     * The passkey section's data, shared by every render of the security page.
     *
     * @return array{passkeys: Collection<int, WebAuthnCredential>, passkeyLimit: int, canRegisterPasskeys: bool}
     */
    private function passkeyViewData(User $user): array
    {
        return [
            'passkeys' => $user->passkeys()->orderBy('created_at')->orderBy('id')->get(),
            'passkeyLimit' => PasskeyController::MAX_PASSKEYS,
            // A forced-SSO account cannot sign in with a passkey, so registering one would be a
            // trap; the section is hidden for it.
            'canRegisterPasskeys' => ! $user->force_sso,
        ];
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function managementThrottleKey(string $action, User $user, Request $request): string
    {
        return '2fa-management:'.$action.':'.$user->getAuthIdentifier().'|'.$request->ip();
    }

    private function recentAuthenticationRequired(): RedirectResponse
    {
        return redirect()->route('admin.2fa.show')
            ->with('warning', 'Sign in again to change two-factor authentication.');
    }

    private function recentAuthenticationWindow(): string
    {
        $seconds = $this->recentAuthentication->timeoutSeconds();
        if ($seconds % 60 === 0) {
            $minutes = intdiv($seconds, 60);

            return $minutes.' '.str('minute')->plural($minutes);
        }

        return $seconds.' seconds';
    }

    /**
     * @return array<string, string>
     */
    private static function sensitiveResponseHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'Referrer-Policy' => 'no-referrer',
        ];
    }
}
