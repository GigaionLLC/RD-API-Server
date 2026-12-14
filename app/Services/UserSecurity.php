<?php

namespace App\Services;

use App\Models\AuthToken;
use App\Models\LdapIdentity;
use App\Models\User;
use App\Models\UserThird;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One account's security surface, for the user edit page and the actions on it.
 *
 * Three separate things answer "how is this account getting in": browser console sessions (rows in
 * the framework's session table), client tokens (the bearer values a RustDesk client was issued),
 * and federated identities (LDAP / OIDC). They are listed together because an administrator
 * investigating a compromise needs all three at once, and because "revoke everything" only makes
 * sense if the page shows everything that exists.
 *
 * Only digests of client tokens are stored, so nothing here can print a usable credential: the
 * listing shows which device and when, never the value.
 *
 * This class is also the only place that knows how the framework's session table is shaped, so
 * both listing and deleting console sessions stay correct if the connection or table is renamed.
 */
class UserSecurity
{
    /**
     * The browser sessions this account currently holds, newest activity first.
     *
     * The payload is never selected: it contains the serialized session, including whatever the
     * console holds in memory.
     *
     * @return Collection<int, object{id: string, ip_address: string|null, user_agent: string|null, last_activity: int}>
     */
    public function sessions(User $user): Collection
    {
        if (! $this->sessionsAreStoredInDatabase()) {
            return collect();
        }

        /** @var Collection<int, object{id: string, ip_address: string|null, user_agent: string|null, last_activity: int}> $rows */
        $rows = $this->sessionTable()
            ->where('user_id', $user->getKey())
            ->orderByDesc('last_activity')
            ->limit(50)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity']);

        return $rows;
    }

    /**
     * Whether console sessions can be listed and revoked at all.
     *
     * Only the database session driver keeps a row per session that can be deleted; the file, cookie
     * and array drivers keep the session outside the database, so the console cannot end one.
     */
    public function sessionsAreStoredInDatabase(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * Delete one stored console session: the browser holding it is signed out on its next request.
     */
    public function revokeSession(User $user, string $id): bool
    {
        if (! $this->sessionsAreStoredInDatabase()) {
            return false;
        }

        return $this->sessionTable()
            ->where('user_id', $user->getKey())
            ->where('id', $id)
            ->delete() > 0;
    }

    /**
     * Delete every stored console session of this account, optionally keeping one (the operator's
     * own, when they are acting on their own account).
     *
     * @return int Number of sessions removed.
     */
    public function revokeSessions(User $user, ?string $keep = null): int
    {
        if (! $this->sessionsAreStoredInDatabase()) {
            return 0;
        }

        $query = $this->sessionTable()->where('user_id', $user->getKey());

        if ($keep !== null && $keep !== '') {
            $query->where('id', '!=', $keep);
        }

        return (int) $query->delete();
    }

    /**
     * The framework's session table on whichever connection it is configured to use.
     */
    private function sessionTable(): Builder
    {
        $connection = config('session.connection');

        return DB::connection(is_string($connection) && $connection !== '' ? $connection : null)
            ->table((string) config('session.table', 'sessions'));
    }

    /**
     * The client tokens issued to this account, newest first.
     *
     * @return Collection<int, AuthToken>
     */
    public function tokens(User $user): Collection
    {
        return AuthToken::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(50)
            ->get();
    }

    /**
     * @return Collection<int, LdapIdentity>
     */
    public function ldapIdentities(User $user): Collection
    {
        return LdapIdentity::query()->where('user_id', $user->getKey())->orderBy('id')->get();
    }

    /**
     * @return Collection<int, UserThird>
     */
    public function ssoIdentities(User $user): Collection
    {
        return UserThird::query()->where('user_id', $user->getKey())->orderBy('id')->get();
    }

    /**
     * Whether the account has a federated (LDAP or OIDC) identity linked.
     */
    public function hasFederatedIdentity(User $user): bool
    {
        return LdapIdentity::query()->where('user_id', $user->getKey())->exists()
            || UserThird::query()->where('user_id', $user->getKey())->exists();
    }

    /**
     * Why unlinking an identity is refused, or null when it is allowed.
     *
     * A federated account's local password is an unguessable value nobody knows (LDAP and OIDC
     * accounts are created that way on purpose), so removing its last identity does lock its owner
     * out until an administrator sets a password — which this console can do, and which is why the
     * unlink is allowed at all. The exception is an account that *requires* SSO: its local password
     * is refused by the sign-in policy, so removing the last identity would leave no way in at all.
     */
    public function unlinkRefusal(User $user, bool $unlinkingLastIdentity): ?string
    {
        if (! $unlinkingLastIdentity) {
            return null;
        }

        if ((bool) $user->force_sso) {
            return 'This account requires SSO sign-in, so its last external identity cannot be unlinked: nobody could sign in afterwards.';
        }

        return null;
    }
}
