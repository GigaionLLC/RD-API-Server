<?php

namespace App\Support;

use App\Http\Middleware\EnsureCredentialVersion;
use App\Models\LoginLog;
use App\Models\User;
use App\Services\LoginAttemptRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The single place a console sign-in is completed, whatever proved the account: password,
 * authenticator app, emailed code, or passkey.
 *
 * Every console entry point funnels through here so the account checks and side effects cannot
 * drift apart between factors — last-login stamps, the one `login_logs` row (through the same
 * App\Services\LoginAttemptRecorder the password path uses), the trusted-network exemption and
 * second-factor budget reset that a fully completed sign-in earns, the credential marker new
 * sessions start from, and the bootstrap-password retirement on first use. The destination is
 * decided by App\Support\PostLoginDestination, so a client account signing in here lands on the
 * self-service area instead of the console.
 */
final class ConsoleSignIn
{
    /** Login-log method: password (optionally with a second factor). */
    public const METHOD_PASSWORD = LoginLog::METHOD_PASSWORD;

    /** Login-log method: a WebAuthn assertion. */
    public const METHOD_PASSKEY = LoginLog::METHOD_PASSKEY;

    public function __construct(private readonly LoginAttemptRecorder $attempts) {}

    /**
     * Complete a console sign-in for an account that has already been proved and checked.
     */
    public function complete(Request $request, User $user, bool $remember, string $method, ?string $username = null): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put(EnsureCredentialVersion::SESSION_KEY, max(1, (int) $user->credential_version));

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        // One attempt row per completed sign-in, method included, through the same recorder as
        // every other path. The attempted name is the one that was submitted (a sign-in by email
        // alias or a differently cased name records what was typed).
        $this->attempts->success($request, $method, $user, $username);

        // A sign-in that satisfied every factor teaches the lockout exemption this network is
        // the account's own, and spends no second-factor budget.
        LoginThrottle::rememberSuccessfulSignIn($user, $request->ip(), $username ?? (string) $user->username);
        SecondFactorBudget::clear($user);

        $this->retireInitialPasswordFile($user);

        return PostLoginDestination::redirect($request, $user);
    }

    /**
     * The reason this account may not sign in at all, or null when it may.
     *
     * Only call this once the account has been proved: every message describes the account, so
     * asking before a credential is verified would let an attacker enumerate accounts. The
     * password path keeps its own sequence (it must not reveal an account's state before the
     * password is checked); this is the shared ordering for factors that prove identity first,
     * such as a passkey.
     *
     * Console authority is deliberately not checked here: signing in is not a console
     * precondition, and App\Support\PostLoginDestination sends an account without a console role
     * to the self-service area. The console itself stays behind the admin/permission middleware.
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
