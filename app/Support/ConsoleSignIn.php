<?php

namespace App\Support;

use App\Http\Middleware\EnsureCredentialVersion;
use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The single place a console sign-in is completed, whatever proved the account: password,
 * authenticator app, emailed code, or passkey.
 *
 * Every console entry point funnels through here so the account checks and side effects
 * cannot drift apart between factors — last-login stamps, the login-log row, the credential
 * marker new sessions start from, and the bootstrap-password retirement on first use.
 */
final class ConsoleSignIn
{
    /** Login-log value: password (optionally with a second factor). */
    public const METHOD_PASSWORD = 'account';

    /** Login-log value: a WebAuthn assertion. */
    public const METHOD_PASSKEY = 'passkey';

    /**
     * Complete a console sign-in for an account that has already been proved and checked.
     */
    public function complete(Request $request, User $user, bool $remember, string $method): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put(EnsureCredentialVersion::SESSION_KEY, max(1, (int) $user->credential_version));

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        LoginLog::create([
            'user_id' => $user->id,
            'type' => $method,
            'client' => 'webadmin',
            'device_id' => null,
            'uuid' => null,
            'ip' => $request->ip(),
            'platform' => 'Web',
            'auth_token_id' => null,
        ]);

        $this->retireInitialPasswordFile($user);

        return redirect()->intended(route('admin.dashboard'));
    }

    /**
     * Whether the account may use the console at all: active, and either a full admin or the
     * holder of at least one scoped admin role.
     */
    public function mayUseConsole(User $user): bool
    {
        return $this->refusalMessage($user) === null;
    }

    /**
     * The reason this account may not enter the console, or null when it may.
     *
     * Only call this once the account has been proved: every message describes the account, so
     * asking before a credential is verified would let an attacker enumerate accounts. The
     * password path keeps its own sequence (it must not reveal an account's state before the
     * password is checked); this is the shared ordering for factors that prove identity first,
     * such as a passkey.
     */
    public function refusalMessage(User $user): ?string
    {
        if ($user->status === User::STATUS_DISABLED) {
            return 'Account disabled';
        }

        if ($user->status === User::STATUS_UNVERIFIED) {
            return 'Account not verified';
        }

        if (! $user->isActive()) {
            return 'This account is disabled.';
        }

        if ($user->force_sso) {
            return 'This account must sign in via SSO.';
        }

        if (! $user->is_admin && $user->adminRoles()->doesntExist()) {
            return 'This account is not an administrator.';
        }

        return null;
    }

    /**
     * Drop the bootstrap credential file once its account has actually signed in.
     *
     * Until that happens the file is the only recovery path for an operator who missed the
     * boot banner, so it is removed on proof of use rather than on a timer.
     */
    public function retireInitialPasswordFile(User $user): void
    {
        if (ProtectedAdministrator::isProtected($user)) {
            InitialAdminPassword::forget();
        }
    }
}
