<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCredentialVersion;
use App\Models\LoginLog;
use App\Models\User;
use App\Services\LdapService;
use App\Services\LocalPasswordHashService;
use App\Services\LoginAttemptRecorder;
use App\Services\OauthService;
use App\Services\SsoRoleSyncService;
use App\Support\AccountPasswordPolicy;
use App\Support\ConsoleSignIn;
use App\Support\InitialAdminPassword;
use App\Support\LoginThrottle;
use App\Support\PostLoginDestination;
use App\Support\ProtectedAdministrator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Session-based authentication for the web area (separate from the client bearer-token auth
 * used by /api/*). Supports local credentials, LDAP, and interactive SSO/OIDC sign-in (the
 * same provider configs the client uses, e.g. Keycloak).
 *
 * The page is shared by everyone with an account: administrators continue into the console at
 * `/admin`, and any other account lands in the self-service area at `/me` (see
 * PostLoginDestination). The sign-in rules themselves are identical; only the destination
 * differs, so a client account no longer has to hold a console role to reach its own data.
 */
class AuthController extends Controller
{
    /** Hash of a random value, checked for unknown names so login timing does not reveal them. */
    private static ?string $dummyHash = null;

    public function __construct(
        private readonly LdapService $ldap,
        private readonly OauthService $oauth,
        private readonly LocalPasswordHashService $passwordHashes,
        private readonly SsoRoleSyncService $ssoRoleSync,
        private readonly LoginAttemptRecorder $attempts,
        private readonly ConsoleSignIn $signIn,
    ) {}

    public function showLogin(): View|RedirectResponse
    {
        if (Auth::check()) {
            $user = Auth::user();

            return $user instanceof User
                ? redirect()->to(PostLoginDestination::homeUrl($user))
                : redirect()->route('admin.login');
        }

        return view('admin.login', ['ssoProviders' => $this->oauth->loginProviders()]);
    }

    /**
     * Begin an interactive SSO sign-in: stash a CSRF state in the session and redirect to the
     * provider's authorization endpoint (callback returns to ssoCallback).
     */
    public function ssoRedirect(Request $request, string $op): RedirectResponse
    {
        $provider = $this->oauth->enabledProvider($op);
        if (! $provider) {
            return redirect()->route('admin.login')->withErrors(['username' => 'Unknown or disabled SSO provider.']);
        }

        $state = Str::random(40);
        $verifier = $provider->pkce_enable ? $this->oauth->pkceVerifier() : '';
        $request->session()->put('admin_sso', [
            'state' => $state,
            'op' => $op,
            'remember' => $request->boolean('remember'),
            'code_verifier' => $verifier,
        ]);

        $url = $this->oauth->webAuthorizationUrl($provider, $state, Str::random(20), $this->ssoCallbackUri($op), $verifier ?: null);
        if ($url === '') {
            // The reason is deliberately not shown here: it can name internal addresses, and
            // this route is reachable before authentication. The server log carries the detail.
            return redirect()->route('admin.login')->withErrors([
                'username' => 'Could not start SSO. The provider could not be reached or validated; see the server log for the reason.',
            ]);
        }

        return redirect()->away($url);
    }

    /**
     * Complete an interactive SSO sign-in: validate state, exchange the code, resolve the local
     * user, enforce console-access rules, and establish the session.
     */
    public function ssoCallback(Request $request, string $op): RedirectResponse
    {
        $stash = (array) $request->session()->pull('admin_sso', []);
        $state = (string) $request->query('state', '');

        if (($stash['op'] ?? null) !== $op || ($stash['state'] ?? null) === null || ! hash_equals((string) $stash['state'], $state)) {
            $this->ssoFailure($request, 'sso_state_invalid');

            return redirect()->route('admin.login')->withErrors(['username' => 'SSO session expired or invalid. Try again.']);
        }

        if ($request->query('error') || ($code = (string) $request->query('code', '')) === '') {
            $this->ssoFailure($request, 'sso_cancelled');

            return redirect()->route('admin.login')->withErrors(['username' => 'SSO sign-in was cancelled or failed.']);
        }

        $provider = $this->oauth->enabledProvider($op);
        if (! $provider) {
            $this->ssoFailure($request, 'sso_unknown_provider');

            return redirect()->route('admin.login')->withErrors(['username' => 'Unknown or disabled SSO provider.']);
        }

        $resolved = $this->oauth->webResolveUser($provider, $code, $this->ssoCallbackUri($op), (string) ($stash['code_verifier'] ?? ''));
        $user = $resolved['user'];
        if (! $user) {
            $this->ssoFailure($request, $resolved['failure'] === 'exchange' ? 'sso_exchange_failed' : 'sso_not_linked');

            // An exchange that never completed is not an account-linking problem, and saying so
            // sends the operator hunting through linked identities for a transport or credential
            // failure the log already explains.
            return redirect()->route('admin.login')->withErrors([
                'username' => $resolved['failure'] === 'exchange'
                    ? 'SSO sign-in could not be completed. The provider exchange failed; see the server log for the reason.'
                    : 'No console account is linked to that identity (and auto-register is off for this provider).',
            ]);
        }

        // Any active account may sign in here; where it lands afterward is decided below. The
        // console itself stays behind the admin/permission middleware.
        if (! $user->isActive()) {
            $this->ssoFailure($request, 'account_disabled', $user);

            return redirect()->route('admin.login')->withErrors(['username' => 'This account is disabled.']);
        }

        // SSO is the trust anchor, so local TOTP is not layered onto this path. Operators must
        // enforce any MFA requirement at the identity provider.
        Auth::login($user, (bool) ($stash['remember'] ?? false));
        $request->session()->regenerate();
        // Role synchronization above may have bumped the credential version. This route is
        // reachable while a session already exists, in which case the middleware's seed-on-login
        // branch never runs and the stale marker would sign the user out on their next click.
        $request->session()->put(EnsureCredentialVersion::SESSION_KEY, max(1, (int) $user->credential_version));
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        $this->attempts->success($request, LoginLog::METHOD_SSO, $user, null, ['type' => LoginLog::TYPE_OAUTH]);
        $this->retireInitialPasswordFile($user);

        return PostLoginDestination::redirect($request, $user);
    }

    /**
     * The absolute console SSO callback URL for a provider (register this with the IdP).
     */
    /**
     * Drop the bootstrap credential file once its account has actually signed in.
     *
     * Until that happens the file is the only recovery path for an operator who missed the boot
     * banner, so it is removed on proof of use rather than on a timer.
     */
    private function retireInitialPasswordFile(User $user): void
    {
        if (ProtectedAdministrator::isProtected($user)) {
            InitialAdminPassword::forget();
        }
    }

    private function ssoCallbackUri(string $op): string
    {
        return route('admin.sso.callback', ['op' => $op]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string', 'max:'.AccountPasswordPolicy::MAX_LENGTH],
        ]);

        // Brute-force protection: 5 failed attempts per account+source per minute (IPv6 callers
        // bucketed per /64), plus a per-account ceiling across all sources that is checked before
        // any LDAP bind (App\Support\LoginThrottle).
        $throttleKey = 'admin-login:'.Str::lower($credentials['username']).'|'.LoginThrottle::ipBucket($request->ip());
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->attempts->failureOnce($throttleKey, $seconds, $request, LoginLog::METHOD_PASSWORD, 'throttled', null, $credentials['username']);

            return back()
                ->withInput($request->only('username'))
                ->withErrors(['username' => "Too many login attempts. Try again in {$seconds} seconds."]);
        }
        if (LoginThrottle::accountLocked($credentials['username'], $request->ip())) {
            $seconds = LoginThrottle::accountAvailableIn($credentials['username']);
            $this->attempts->failureOnce(Str::lower($credentials['username']).'|'.LoginThrottle::ipBucket($request->ip()), $seconds, $request, LoginLog::METHOD_PASSWORD, 'account_locked', null, $credentials['username']);

            return back()
                ->withInput($request->only('username'))
                ->withErrors(['username' => "Too many login attempts. Try again in {$seconds} seconds."]);
        }

        // LDAP first: on success sync the user and establish the session directly. On failure,
        // fall back to the unchanged local-credentials path.
        $authenticated = false;
        if ($this->ldap->enabled()) {
            $attrs = $this->ldap->authenticate($credentials['username'], $credentials['password']);
            if ($attrs !== null) {
                // Authenticate only the persisted provider/subject-linked user returned by LDAP.
                // The submitted username is never used to select an existing local account.
                $linkedUser = $this->ldap->syncUser($attrs);
                // Reconcile before establishing the session: a grant or revocation bumps the
                // credential version, and the session must be seeded with the value that results.
                $this->ssoRoleSync->syncFromLdap($linkedUser, $attrs, 'console_ldap', $request->ip());
                Auth::login($linkedUser, $request->boolean('remember'));
                $request->session()->put(EnsureCredentialVersion::SESSION_KEY, max(1, (int) $linkedUser->credential_version));
                $authenticated = true;
            }
        }

        if (! $authenticated) {
            if (! Auth::attempt($credentials, $request->boolean('remember'))) {
                // Unknown names pay for one hash check too, so timing does not reveal them.
                $knownId = User::where('username', $credentials['username'])->value('id');
                if ($knownId === null) {
                    Hash::check($credentials['password'], self::dummyHash());
                }
                RateLimiter::hit($throttleKey);
                LoginThrottle::recordAccountFailure($credentials['username']);
                $this->attempts->failure($request, LoginLog::METHOD_PASSWORD, 'invalid_credentials', is_numeric($knownId) ? (int) $knownId : null, $credentials['username']);

                return back()
                    ->withInput($request->only('username'))
                    ->withErrors(['username' => 'Invalid username or password.']);
            }

            /** @var User $localUser */
            $localUser = Auth::user();
            if (! $this->passwordHashes->upgradeIfNeeded($localUser, $credentials['password'])) {
                Auth::logout();
                RateLimiter::hit($throttleKey);
                LoginThrottle::recordAccountFailure($credentials['username']);
                $this->attempts->failure($request, LoginLog::METHOD_PASSWORD, 'invalid_credentials', (int) $localUser->id, $credentials['username']);

                return back()
                    ->withInput($request->only('username'))
                    ->withErrors(['username' => 'Invalid username or password.']);
            }

            // SSO-only accounts may not authenticate with the local password (LDAP, which sets
            // $authenticated above, is still allowed). Checked only after a correct password so
            // the message cannot be used to discover which accounts exist or are SSO-only.
            if ($localUser->force_sso) {
                Auth::logout();
                RateLimiter::clear($throttleKey);
                LoginThrottle::clearAccount($credentials['username']);
                $this->attempts->failure($request, LoginLog::METHOD_PASSWORD, 'sso_required', (int) $localUser->id, $credentials['username']);

                return back()
                    ->withInput($request->only('username'))
                    ->withErrors(['username' => 'This account must sign in via SSO.']);
            }
        }

        // Credentials accepted — clear the failure counters for this account.
        RateLimiter::clear($throttleKey);
        LoginThrottle::clearAccount($credentials['username']);

        /** @var User $user */
        $user = Auth::user();
        $method = $authenticated ? LoginLog::METHOD_LDAP : LoginLog::METHOD_PASSWORD;

        // Signed in. Console access is not a sign-in precondition: the account is sent to the
        // console or to the self-service area once any second factor has been satisfied, and
        // per-area console access is enforced by the admin/permission middleware.
        if ($user->status === User::STATUS_DISABLED) {
            Auth::logout();
            $this->attempts->failure($request, $method, 'account_disabled', (int) $user->id, $credentials['username']);

            return back()->withErrors(['username' => 'Account disabled']);
        }

        if ($user->status === User::STATUS_UNVERIFIED) {
            Auth::logout();
            $this->attempts->failure($request, $method, 'account_unverified', (int) $user->id, $credentials['username']);

            return back()->withErrors(['username' => 'Account not verified']);
        }

        if (! $user->isActive()) {
            Auth::logout();
            $this->attempts->failure($request, $method, 'account_disabled', (int) $user->id, $credentials['username']);

            return back()->withErrors(['username' => 'This account is disabled.']);
        }

        // Second factor: if TOTP is enabled, defer login to the challenge step (the user is
        // logged back out and only re-authenticated once a valid code is supplied). The attempt is
        // recorded when the challenge resolves (TwoFactorController), not here.
        if ($user->two_factor_enabled && $user->two_factor_secret) {
            return TwoFactorController::startChallenge($request, $user, $request->boolean('remember'));
        }

        // Email login verification applies to the console exactly as it does to the client API.
        if ($user->login_verify === User::LOGIN_VERIFY_EMAIL) {
            return TwoFactorController::startEmailChallenge($request, $user, $request->boolean('remember'));
        }

        // Local credentials (or LDAP) are the proving factor from here on, so the shared sign-in
        // funnel records the session, the login-log row (attempted name included), the trusted
        // network and the credential marker, then routes the account to the console or the
        // self-service area.
        return $this->signIn->complete($request, $user, $request->boolean('remember'), $method, $credentials['username']);
    }

    /**
     * Record a failed console SSO callback. The provider key is not free text from the user, but
     * the attempted identity is unknown until the exchange succeeds, so only a resolved user is
     * attached.
     */
    private function ssoFailure(Request $request, string $reason, ?User $user = null): void
    {
        $this->attempts->failure($request, LoginLog::METHOD_SSO, $reason, $user?->id, $user?->username, ['type' => LoginLog::TYPE_OAUTH]);
    }

    private static function dummyHash(): string
    {
        return self::$dummyHash ??= Hash::make(Str::random(40));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
