<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuthToken;
use App\Models\LoginLog;
use App\Models\User;
use App\Services\LdapService;
use App\Services\LocalPasswordHashService;
use App\Services\LoginAttemptRecorder;
use App\Services\OauthService;
use App\Services\SsoRoleSyncService;
use App\Services\TwoFactorService;
use App\Support\AccountPasswordPolicy;
use App\Support\LoginThrottle;
use App\Support\SecondFactorBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Account login / logout / current-user endpoints for the RustDesk client
 * (docs/modernization/02-client-api-contract.md §3, §4).
 */
class LoginController extends Controller
{
    /** Argon2id/bcrypt hash of a random value, checked when no account matches (timing parity). */
    private static ?string $dummyHash = null;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly OauthService $oauth,
        private readonly LdapService $ldap,
        private readonly LocalPasswordHashService $passwordHashes,
        private readonly SsoRoleSyncService $ssoRoleSync,
        private readonly LoginAttemptRecorder $attempts,
    ) {}

    /**
     * GET /api/login-options
     * The client reads the list of available SSO providers (Go LoginOptions parity). The
     * response is an array of strings:
     *   - "common-oidc/<json>" — one entry, json is an array of {"name":"<op>"} descriptors
     *   - "oidc/<op>"          — one entry per enabled provider
     * Returns an empty array when no providers are enabled (backward-compatible).
     */
    public function loginOptions(): JsonResponse
    {
        $ops = $this->oauth->enabledProviderKeys();

        if ($ops === []) {
            return response()->json([]);
        }

        $descriptors = array_map(static fn (string $op): array => ['name' => $op], $ops);

        $options = ['common-oidc/'.json_encode($descriptors, JSON_UNESCAPED_SLASHES)];
        foreach ($ops as $op) {
            $options[] = 'oidc/'.$op;
        }

        return response()->json($options);
    }

    /**
     * POST /api/login
     * First call: account + password. Negotiates 2FA per the contract:
     *   - login_verify == 'totp'  → return a bound email_check/tfa_check challenge
     *   - login_verify == 'email' → mail a code and return a bound email_check challenge
     * Second call (type == 'email_code'): verify the bound email/TOTP challenge, then issue.
     */
    public function login(Request $request): JsonResponse
    {
        $username = trim((string) $request->input('username', ''));
        $passwordInput = $request->input('password', '');
        $password = is_string($passwordInput) ? $passwordInput : '';
        $type = (string) $request->input('type', '');
        $firstFactor = $this->ldap->enabled() ? LoginLog::METHOD_LDAP : LoginLog::METHOD_PASSWORD;

        if ($username === '') {
            return $this->rejected($request, 'Username is required', $firstFactor, 'invalid_request', null, null);
        }

        // The stock email_code request intentionally omits the password. Bound only the
        // credentials first step and retain the client's HTTP 200 error contract.
        if ($type !== 'email_code'
            && (! is_string($passwordInput) || mb_strlen($password) > AccountPasswordPolicy::MAX_LENGTH)) {
            return $this->rejected($request, 'Invalid username or password', $firstFactor, 'invalid_request', null, $username);
        }

        // Per-account ceiling across all source addresses, checked before any LDAP bind so this
        // endpoint cannot be used to lock directory accounts faster than the ceiling allows.
        // A network this account recently signed in from is exempt (lockout-abuse protection).
        if ($type !== 'email_code' && LoginThrottle::accountLocked($username, $request->ip())) {
            $this->attempts->failureOnce(
                Str::lower($username).'|'.LoginThrottle::ipBucket($request->ip()),
                60,
                $request,
                $firstFactor,
                'account_locked',
                null,
                $username,
                LoginAttemptRecorder::clientContext($request),
            );

            return response()->json(
                ['error' => 'Too many login attempts. Please wait a few minutes and try again.'],
                429,
            );
        }

        // LDAP first-factor: on a credentials submission (not the email_code second step),
        // resolve the authenticated provider/subject link before any local lookup. The exact
        // linked user is authoritative; the submitted username must never select a local account.
        $ldapAuthenticated = false;
        $ldapUser = null;
        if ($type !== 'email_code' && $this->ldap->enabled()) {
            $attrs = $this->ldap->authenticate($username, $password);
            if ($attrs !== null) {
                $ldapUser = $this->ldap->syncUser($attrs);
                $this->ssoRoleSync->syncFromLdap($ldapUser, $attrs, 'client_ldap', $request->ip());
                $ldapAuthenticated = true;
            }
        }

        /** @var User|null $user */
        $user = $ldapUser;
        if ($user === null) {
            $user = User::where('username', $username)
                ->orWhere('email', $username)
                ->first();
        }

        $rustdeskId = (string) $request->input('id', '');
        $uuid = (string) $request->input('uuid', '');

        // --- Second-factor submission ---------------------------------------------------
        if ($type === 'email_code') {
            // No account state is revealed here: this request carries no password.
            $secondFactor = $user?->login_verify === User::LOGIN_VERIFY_TOTP
                ? LoginLog::METHOD_TOTP
                : LoginLog::METHOD_EMAIL_CODE;
            if (! $user || ! $user->isActive()) {
                return $this->rejected($request, 'Wrong or expired verification code', $secondFactor, 'invalid_code', $user, $username);
            }

            $verificationCode = (string) ($request->input('verificationCode') ?? $request->input('code') ?? '');
            $secret = (string) $request->input('secret', '');

            // The per-user second-factor budget (shared with the console) is consumed inside
            // TwoFactorService once a genuine bound challenge is found, before the code is
            // checked. Requests without a valid challenge never touch it, so someone who only
            // knows the account name cannot burn the real user's budget.
            $verified = false;
            if ($user->login_verify === User::LOGIN_VERIFY_EMAIL) {
                $verified = $this->twoFactor->verifyEmailCode(
                    $user,
                    $rustdeskId,
                    $uuid,
                    $secret,
                    $verificationCode,
                );
            } elseif ($user->login_verify === User::LOGIN_VERIFY_TOTP) {
                // Stock Flutter sends both fields with the same code. Requiring that exact
                // shape avoids ambiguous parameter handling before consuming the challenge.
                $tfaCode = (string) $request->input('tfaCode', '');
                $verified = $verificationCode !== ''
                    && $tfaCode !== ''
                    && hash_equals($verificationCode, $tfaCode)
                    && $this->twoFactor->verifyTotpChallenge(
                        $user,
                        $rustdeskId,
                        $uuid,
                        $secret,
                        $tfaCode,
                    );
            }

            if (! $verified) {
                return $this->rejected($request, 'Wrong or expired verification code', $secondFactor, 'invalid_code', $user, $username);
            }

            return response()->json($this->signedIn($user, $request, $secondFactor, $username));
        }

        // First-factor: verify the password. LDAP-verified logins skip the local hash check
        // (LDAP users authenticate against the directory, not the local password). A missing
        // account still pays for one hash check, so response time does not reveal whether the
        // name exists, and account state is only disclosed after a correct password.
        if (! $ldapAuthenticated) {
            $storedHash = $user !== null ? (string) $user->password : self::dummyHash();
            $passwordValid = $password !== '' && Hash::check($password, $storedHash);

            if ($user === null || ! $passwordValid || ! $this->passwordHashes->upgradeIfNeeded($user, $password)) {
                LoginThrottle::recordAccountFailure($username);

                return $this->rejected($request, 'Invalid username or password', $firstFactor, 'invalid_credentials', $user, $username);
            }
        }

        if (! $user) {
            LoginThrottle::recordAccountFailure($username);

            return $this->rejected($request, 'Invalid username or password', $firstFactor, 'invalid_credentials', null, $username);
        }

        LoginThrottle::clearAccount($username);
        $method = $ldapAuthenticated ? LoginLog::METHOD_LDAP : LoginLog::METHOD_PASSWORD;

        // Reject non-active accounts with a status-specific message before any token issuance.
        if ($user->status === User::STATUS_DISABLED) {
            return $this->rejected($request, 'Account disabled', $method, 'account_disabled', $user, $username);
        }
        if ($user->status === User::STATUS_UNVERIFIED) {
            return $this->rejected($request, 'Account not verified', $method, 'account_unverified', $user, $username);
        }
        if (! $user->isActive()) {
            return $this->rejected($request, 'This account is disabled', $method, 'account_disabled', $user, $username);
        }

        // SSO-only accounts may not authenticate with a local password. The LDAP path (which
        // sets $ldapAuthenticated) and the OIDC flow are unaffected — only block the local
        // password submission (a credentials first-factor that did not pass LDAP).
        if ($user->force_sso && ! $ldapAuthenticated) {
            return $this->rejected($request, 'This account must sign in via SSO', $method, 'sso_required', $user, $username);
        }

        // TOTP submitted alongside credentials (client may send tfaCode immediately).
        $tfaCode = (string) ($request->input('tfaCode') ?? '');

        // --- 2FA negotiation -------------------------------------------------------------
        if ($user->login_verify === User::LOGIN_VERIFY_TOTP) {
            // Preserve the one-request custom-client path when password and TOTP arrive
            // together. The stock Flutter client instead uses the bound second step below.
            if ($tfaCode !== '') {
                if (! SecondFactorBudget::consume($user)) {
                    return $this->tooManySecondFactorAttempts();
                }
                if (! $this->twoFactor->verifyTotp($user, $tfaCode)) {
                    // Counts toward the per-account ceiling, so a leaked password does not allow
                    // unlimited distributed guessing of the second factor on this path.
                    LoginThrottle::recordAccountFailure($username);

                    return $this->rejected($request, 'Wrong 2FA code', LoginLog::METHOD_TOTP, 'invalid_code', $user, $username);
                }

                return response()->json($this->signedIn($user, $request, LoginLog::METHOD_TOTP, $username));
            }

            if ($rustdeskId === '' || $uuid === ''
                || mb_strlen($rustdeskId) > 255 || mb_strlen($uuid) > 255) {
                return $this->rejected($request, 'Device identity is required for two-factor verification', LoginLog::METHOD_TOTP, 'missing_device_identity', $user, $username);
            }

            $challengeSecret = $this->twoFactor->issueTotpChallenge($user, $uuid, $rustdeskId);

            // Flutter enters the verification dialog only for type=email_check and selects
            // its TOTP variant via tfa_type=tfa_check. It echoes the opaque challenge secret.
            return response()->json([
                'type' => 'email_check',
                'tfa_type' => 'tfa_check',
                'secret' => $challengeSecret,
                'user' => $this->userPayload($user),
            ]);
        }

        if ($user->login_verify === User::LOGIN_VERIFY_EMAIL) {
            if ($rustdeskId === '' || $uuid === ''
                || mb_strlen($rustdeskId) > 255 || mb_strlen($uuid) > 255) {
                return $this->rejected($request, 'Device identity is required for email verification', LoginLog::METHOD_EMAIL_CODE, 'missing_device_identity', $user, $username);
            }
            if (empty($user->email)) {
                return $this->rejected($request, 'No email address is configured for this account', LoginLog::METHOD_EMAIL_CODE, 'no_email', $user, $username);
            }

            $challenge = $this->twoFactor->issueEmailCode($user, $uuid, $rustdeskId);

            Mail::raw(
                "Your RustDesk verification code is: {$challenge['code']}\n\nIt expires in 5 minutes.",
                function ($message) use ($user): void {
                    $message->to($user->email)->subject('RustDesk verification code');
                }
            );

            return response()->json([
                // The stock Flutter client switches on type=email_check and needs user.name
                // to populate the username on its second request.
                'type' => 'email_check',
                'tfa_type' => 'email_check',
                'secret' => $challenge['secret'],
                'user' => $this->userPayload($user),
            ]);
        }

        // No second factor required.
        return response()->json($this->signedIn($user, $request, $method, $username));
    }

    /**
     * Record a failed attempt and return the client's HTTP 200 error body (contract §3).
     */
    private function rejected(Request $request, string $error, string $method, string $reason, ?User $user, ?string $username): JsonResponse
    {
        $this->attempts->failure(
            $request,
            $method,
            $reason,
            $user?->id,
            $username,
            LoginAttemptRecorder::clientContext($request),
        );

        return response()->json(['error' => $error]);
    }


    /**
     * A full sign-in (every required factor passed): reset the second-factor budget, remember
     * the caller's network for the lockout exemption, and issue the token.
     *
     * @return array<string, mixed>
     */
    private function signedIn(User $user, Request $request, string $method, string $submittedName): array
    {
        SecondFactorBudget::clear($user);
        LoginThrottle::rememberSuccessfulSignIn($user, $request->ip(), $submittedName);

        return $this->authBody($user, $request, $method, $submittedName);
    }

    private function tooManySecondFactorAttempts(): JsonResponse
    {
        return response()->json(
            ['error' => 'Too many verification attempts. Please wait a few minutes and try again.'],
            429,
        );
    }

    private static function dummyHash(): string
    {
        return self::$dummyHash ??= Hash::make(Str::random(40));
    }

    /**
     * POST /api/logout — revoke the presented bearer token.
     */
    public function logout(Request $request): JsonResponse
    {
        $authToken = $request->attributes->get('auth_token');

        if ($authToken instanceof AuthToken) {
            $authToken->forceFill(['status' => AuthToken::STATUS_REVOKED])->save();
        }

        return response()->json((object) []);
    }

    /**
     * POST /api/currentUser and GET /api/user/info — return the current UserPayload.
     */
    public function currentUser(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($this->userPayload($user));
    }

    /**
     * Issue a bearer AuthToken and assemble the AuthBody (contract §3b).
     *
     * @return array<string, mixed>
     */
    private function authBody(User $user, Request $request, string $method, string $username): array
    {
        $token = $this->issueToken($user, $request);
        $this->attempts->success(
            $request,
            $method,
            $user,
            $username,
            ['auth_token_id' => (int) $token->id] + LoginAttemptRecorder::clientContext($request),
        );

        return [
            'access_token' => $token->token,
            'type' => 'access_token',
            'tfa_type' => '',
            'secret' => '',
            'user' => $this->userPayload($user),
        ];
    }

    /**
     * Persist a fresh AuthToken for this login.
     */
    private function issueToken(User $user, Request $request): AuthToken
    {
        $device = $request->input('deviceInfo', []);
        $device = is_array($device) ? $device : [];

        return AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => max(1, (int) $user->credential_version),
            'rustdesk_id' => (string) $request->input('id', '') ?: null,
            'uuid' => (string) $request->input('uuid', '') ?: null,
            'device_os' => (string) ($device['os'] ?? '') ?: null,
            'device_type' => (string) ($device['type'] ?? '') ?: null,
            'device_name' => (string) ($device['name'] ?? '') ?: null,
            'token' => Str::random(60),
            'is_admin' => (bool) $user->is_admin,
            'status' => AuthToken::STATUS_ACTIVE,
            'expires_at' => now()->addDays((int) config('rustdesk.token_ttl_days', 90)),
            'last_used_at' => now(),
        ]);
    }

    /**
     * Build the UserPayload sub-object (contract §3b).
     *
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'name' => (string) $user->username,
            'display_name' => (string) ($user->display_name ?? ''),
            'avatar' => (string) ($user->avatar ?? ''),
            'email' => (string) ($user->email ?? ''),
            'note' => (string) ($user->note ?? ''),
            'status' => (int) $user->status,
            'is_admin' => (bool) $user->is_admin,
            'third_auth_type' => '',
            'info' => [
                'email_verification' => $user->login_verify === User::LOGIN_VERIFY_EMAIL,
                'email_alarm_notification' => (bool) $user->email_alarm_notification,
                'login_device_whitelist' => [],
            ],
        ];
    }
}
