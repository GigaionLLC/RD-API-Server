<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuthToken;
use App\Models\LdapIdentity;
use App\Models\User;
use App\Models\UserThird;
use App\Services\AdminScopeService;
use App\Services\UserSecurity;
use App\Support\ProtectedAdministrator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Security actions on one account, from the user edit page: end console sessions, revoke client
 * tokens, reset two-factor enrollment, and unlink a federated identity.
 *
 * These are the actions an operator needs when an account is compromised or its owner has lost a
 * factor, and all four already exist on the account holder's side or in an artisan command. What
 * they add up to is "take away a way in", so each one is permission-checked per account, subject to
 * the full-administrator rule for privileged accounts, and recorded: the `console.audit` middleware
 * writes the request row, and each action also emits a Log notice naming the actor and the target
 * because a security log entry should say what was removed in prose.
 */
class UserSecurityController extends Controller
{
    public function __construct(
        private readonly AdminScopeService $scope,
        private readonly UserSecurity $security,
    ) {}

    /**
     * DELETE /admin/users/{user}/sessions/{session} — sign out one console session.
     *
     * Deleting the row is the whole mechanism: the session driver reads it on the browser's next
     * request, finds nothing, and the next request is anonymous. Ending the session the operator is
     * currently using therefore logs them out too, which is the honest outcome.
     */
    public function revokeSession(Request $request, User $user, string $session): RedirectResponse
    {
        $this->authorizeManagement($request, $user);
        $this->requireDatabaseSessions();

        // Captured before any sign-out: logging the current device out clears the request's user
        // resolver, and an audit line without an actor is the one thing it must not lose.
        $actorId = $request->user()?->getAuthIdentifier();
        $ip = $request->ip();

        if (hash_equals((string) $request->session()->getId(), $session)) {
            Auth::logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $this->security->revokeSession($user, $session);

            Log::notice('Console session ended by its own operator from the user edit page.', [
                'actor_id' => $actorId,
                'user_id' => $user->getKey(),
                'ip' => $ip,
            ]);

            return redirect()
                ->route('admin.login')
                ->with('status', 'That was your current session, so you have been signed out.');
        }

        if (! $this->security->revokeSession($user, $session)) {
            return $this->backToUser($user)->withErrors([
                'sessions' => 'That session has already ended.',
            ]);
        }

        Log::notice('Console session ended from the user edit page.', [
            'actor_id' => $actorId,
            'user_id' => $user->getKey(),
            'session_id' => $session,
            'ip' => $ip,
        ]);

        return $this->backToUser($user)->with('status', 'Session ended.');
    }

    /**
     * DELETE /admin/users/{user}/sessions — sign out every console session of the account.
     *
     * Acting on your own account keeps the session you are using, so the button does what an
     * operator expects ("sign out my other browsers") instead of ejecting them from the page they
     * clicked it on. The message says which happened.
     */
    public function revokeSessions(Request $request, User $user): RedirectResponse
    {
        $this->authorizeManagement($request, $user);
        $this->requireDatabaseSessions();

        $self = (int) $request->user()->id === (int) $user->id;
        $kept = $self ? (string) $request->session()->getId() : null;
        $count = $this->security->revokeSessions($user, $kept);

        Log::notice('Console sessions ended from the user edit page.', [
            'actor_id' => $request->user()->getAuthIdentifier(),
            'user_id' => $user->getKey(),
            'sessions' => $count,
            'kept_current' => $self,
            'ip' => $request->ip(),
        ]);

        if ($count === 0) {
            return $this->backToUser($user)->with('status', $self
                ? 'No other session was stored for this account.'
                : 'No stored session was left to end.');
        }

        return $this->backToUser($user)->with('status', $count.' session(s) ended.'
            .($self ? ' The session you are using was kept.' : ''));
    }

    /**
     * DELETE /admin/users/{user}/tokens/{token} — revoke one client token.
     */
    public function revokeToken(Request $request, User $user, AuthToken $token): RedirectResponse
    {
        $this->authorizeManagement($request, $user);

        // A token from another account would let a manager of one user disable another user's
        // device, so the pair is checked rather than either alone.
        abort_unless((int) $token->user_id === (int) $user->id, 404);

        if ((int) $token->status === AuthToken::STATUS_REVOKED) {
            return $this->backToUser($user)->with('status', 'That client token was already revoked.');
        }

        $token->forceFill(['status' => AuthToken::STATUS_REVOKED])->save();

        Log::notice('Client token revoked from the user edit page.', [
            'actor_id' => $request->user()->getAuthIdentifier(),
            'user_id' => $user->getKey(),
            'token_id' => $token->getKey(),
            'rustdesk_id' => $token->rustdesk_id,
            'ip' => $request->ip(),
        ]);

        return $this->backToUser($user)->with('status', 'Client token revoked. The device is '
            .'signed out on its next request and has to authenticate again.');
    }

    /**
     * DELETE /admin/users/{user}/tokens — revoke every active client token of the account.
     */
    public function revokeTokens(Request $request, User $user): RedirectResponse
    {
        $this->authorizeManagement($request, $user);

        $count = AuthToken::query()
            ->where('user_id', $user->getKey())
            ->where('status', AuthToken::STATUS_ACTIVE)
            ->update(['status' => AuthToken::STATUS_REVOKED]);

        Log::notice('All client tokens revoked from the user edit page.', [
            'actor_id' => $request->user()->getAuthIdentifier(),
            'user_id' => $user->getKey(),
            'tokens' => $count,
            'ip' => $request->ip(),
        ]);

        return $this->backToUser($user)->with('status', $count === 0
            ? 'No active client token was left to revoke.'
            : $count.' active client token(s) revoked. Those devices must authenticate again.');
    }

    /**
     * POST /admin/users/{user}/two-factor/reset — remove the account's second factor.
     *
     * The break-glass administrator is refused: the point of that account is that it survives a
     * broken console, and stripping its factor from inside the console is the one change that could
     * hand it to a stolen session. The shell command is the path for that account, because whoever
     * runs it already holds the database.
     *
     * The four columns are written in one statement because the schema enforces them as one state:
     * a cleared secret with `login_verify` still `totp` (or the reverse) violates the constraint.
     */
    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        $this->authorizeManagement($request, $user);

        if (ProtectedAdministrator::isProtected($user)) {
            return $this->backToUser($user)->withErrors([
                'two_factor' => 'The break-glass administrator keeps its second factor here. Use '
                    .'`php artisan rustdesk:admin:reset '.$user->username.' --clear-2fa` from a shell.',
            ]);
        }

        $cleared = DB::transaction(function () use ($user): bool {
            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());

            $enrolled = (bool) $locked->two_factor_enabled
                || $locked->two_factor_secret !== null
                || $locked->two_factor_confirmed_at !== null
                || $locked->two_factor_recovery_codes !== null;

            if (! $enrolled) {
                return false;
            }

            $locked->forceFill([
                'two_factor_enabled' => false,
                'two_factor_secret' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_last_counter' => null,
                // Email verification is a separate factor and stays as configured; a pending TOTP
                // state cannot survive the cleared secret.
                'login_verify' => $locked->login_verify === User::LOGIN_VERIFY_TOTP
                    ? User::LOGIN_VERIFY_OFF
                    : $locked->login_verify,
            ])->save();

            return true;
        });

        if (! $cleared) {
            return $this->backToUser($user)->with('status', 'This account has no two-factor enrollment to reset.');
        }

        Log::notice('Two-factor enrollment reset from the user edit page.', [
            'actor_id' => $request->user()->getAuthIdentifier(),
            'user_id' => $user->getKey(),
            'ip' => $request->ip(),
        ]);

        return $this->backToUser($user)->with('status', 'Two-factor enrollment and recovery codes '
            .'removed. The account can enrol a new authenticator at its next sign-in.');
    }

    /**
     * DELETE /admin/users/{user}/identities/{kind}/{identity} — unlink one LDAP or SSO identity.
     *
     * This is what makes a stuck federated account recoverable: the local password column holds an
     * unguessable value while an identity is linked (a federated account cannot be given a password),
     * so unlinking is the step that lets an administrator set one. Removing the last identity
     * therefore warns that a password has to follow — unless the account requires SSO, where nothing
     * could sign in afterwards and the unlink is refused.
     */
    public function unlinkIdentity(Request $request, User $user, string $kind, int $identity): RedirectResponse
    {
        $this->authorizeManagement($request, $user);

        /** @var LdapIdentity|UserThird|null $row */
        $row = match ($kind) {
            'ldap' => LdapIdentity::query()->where('user_id', $user->getKey())->find($identity),
            'sso' => UserThird::query()->where('user_id', $user->getKey())->find($identity),
            default => null,
        };

        abort_if($row === null, 404);

        $remaining = $this->security->ldapIdentities($user)->count()
            + $this->security->ssoIdentities($user)->count();
        $isLast = $remaining <= 1;

        $refusal = $this->security->unlinkRefusal($user, $isLast);
        if ($refusal !== null) {
            return $this->backToUser($user)->withErrors(['identities' => $refusal]);
        }

        $label = $row instanceof UserThird
            ? trim(($row->name ?: (string) $row->username).' ('.(string) $row->op.')')
            : (string) $row->provider;

        $row->delete();

        Log::notice('Federated identity unlinked from the user edit page.', [
            'actor_id' => $request->user()->getAuthIdentifier(),
            'user_id' => $user->getKey(),
            'kind' => $kind,
            'identity_id' => $identity,
            'ip' => $request->ip(),
        ]);

        return $this->backToUser($user)->with('status', $isLast
            ? $label.' unlinked. This account now has no external identity: set a local password below '
                .'or its owner cannot sign in.'
            : $label.' unlinked.');
    }

    /**
     * The route group already requires `users.edit`; this narrows it to the accounts this actor may
     * touch, and applies the full-administrator rule to privileged ones.
     */
    private function authorizeManagement(Request $request, User $user): void
    {
        $this->scope->authorizeUser($request->user(), $user, 'users.edit');
        $this->scope->authorizePrivilegedAccount($request->user(), $user);
    }

    /**
     * Session rows only exist under the database session driver; on other drivers the console cannot
     * end one session ahead of its natural expiry, so the action says so instead of silently doing
     * nothing.
     */
    private function requireDatabaseSessions(): void
    {
        abort_unless(
            $this->security->sessionsAreStoredInDatabase(),
            409,
            'This console stores sessions in the "'.(string) config('session.driver')
                .'" driver, so individual sessions cannot be ended. Change SESSION_DRIVER to "database".',
        );
    }

    private function backToUser(User $user): RedirectResponse
    {
        return redirect(route('admin.users.edit', $user).'#security');
    }
}
