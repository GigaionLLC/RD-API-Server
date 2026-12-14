<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Models\AuthToken;
use App\Models\Device;
use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The account's own sign-ins: browser sessions and RustDesk client tokens.
 *
 * Both halves are read and revoked through the signed-in account's id, so a token or session
 * belonging to somebody else is never addressable from here — it simply does not resolve.
 *
 * Browser sessions come from the configured session store. Only the database driver can list
 * them (a file or cookie store has no queryable record), in which case the page says so and
 * offers the client-token actions that still apply.
 */
class SessionController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $consoleSessions = $this->consoleSessions($user, (string) $request->session()->getId());
        $clientTokens = AuthToken::query()
            ->where('user_id', $user->id)
            ->where('status', AuthToken::STATUS_ACTIVE)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();

        return view('me.sessions.index', [
            'consoleSessions' => $consoleSessions,
            'consoleSessionsAvailable' => $this->consoleSessionsAvailable(),
            'clientTokens' => $clientTokens,
            'tokenIps' => $this->tokenIps($user, $clientTokens),
        ]);
    }

    /**
     * Revoke one RustDesk client token. The next request that client makes is rejected, which
     * is what signs it out.
     */
    public function destroyClientToken(Request $request, string $token): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $revoked = AuthToken::query()
            ->where('user_id', $user->id)
            ->where('status', AuthToken::STATUS_ACTIVE)
            ->whereKey($this->numericKey($token))
            ->update(['status' => AuthToken::STATUS_REVOKED]);

        return $revoked > 0
            ? redirect()->route('me.sessions.index')->with('status', 'Client token revoked. That RustDesk client is signed out.')
            : redirect()->route('me.sessions.index')->with('warning', 'That client token no longer exists.');
    }

    public function destroyAllClientTokens(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $revoked = AuthToken::query()
            ->where('user_id', $user->id)
            ->where('status', AuthToken::STATUS_ACTIVE)
            ->update(['status' => AuthToken::STATUS_REVOKED]);

        return redirect()
            ->route('me.sessions.index')
            ->with('status', $revoked === 1
                ? 'Revoked 1 client token. That RustDesk client is signed out.'
                : "Revoked {$revoked} client tokens. Those RustDesk clients are signed out.");
    }

    /**
     * Sign out one other browser session of this account.
     */
    public function destroyConsoleSession(Request $request, string $session): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->consoleSessionsAvailable()) {
            return redirect()->route('me.sessions.index')
                ->with('warning', 'Browser sessions cannot be listed with the configured session driver.');
        }

        if ($this->isOpaqueSessionId($session) === false) {
            return redirect()->route('me.sessions.index')->with('warning', 'That session no longer exists.');
        }

        if (hash_equals((string) $request->session()->getId(), $session)) {
            return redirect()->route('me.sessions.index')
                ->with('warning', 'Use "Sign out" to end the session you are using.');
        }

        $deleted = $this->sessionTable()
            ->where('user_id', $user->id)
            ->where('id', $session)
            ->delete();

        return $deleted > 0
            ? redirect()->route('me.sessions.index')->with('status', 'That browser session was signed out.')
            : redirect()->route('me.sessions.index')->with('warning', 'That session no longer exists.');
    }

    /**
     * Sign out every other browser session of this account, keeping the current one.
     */
    public function destroyOtherConsoleSessions(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $this->consoleSessionsAvailable()) {
            return redirect()->route('me.sessions.index')
                ->with('warning', 'Browser sessions cannot be listed with the configured session driver.');
        }

        $deleted = $this->sessionTable()
            ->where('user_id', $user->id)
            ->where('id', '!=', (string) $request->session()->getId())
            ->delete();

        return redirect()
            ->route('me.sessions.index')
            ->with('status', $deleted === 1
                ? 'Signed out 1 other browser session.'
                : "Signed out {$deleted} other browser sessions.");
    }

    /**
     * The account's browser sessions, current first. An empty list is the honest answer when the
     * session driver cannot be queried.
     *
     * @return list<array{id: string, ip_address: string|null, user_agent: string|null, agent: string, last_activity: int, current: bool}>
     */
    private function consoleSessions(User $user, string $currentSessionId): array
    {
        if (! $this->consoleSessionsAvailable()) {
            return [];
        }

        return $this->sessionTable()
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(function (object $row) use ($currentSessionId): array {
                $agent = $row->user_agent;
                $agent = is_scalar($agent) ? (string) $agent : null;

                return [
                    'id' => (string) $row->id,
                    'ip_address' => is_scalar($row->ip_address) ? (string) $row->ip_address : null,
                    'user_agent' => $agent,
                    'agent' => $this->describeAgent($agent),
                    'last_activity' => (int) $row->last_activity,
                    'current' => hash_equals($currentSessionId, (string) $row->id),
                ];
            })
            ->sortByDesc('current')
            ->values()
            ->all();
    }

    /**
     * A short "browser on system" label for a stored user agent. The full string stays available
     * as a tooltip; this is only what fits in a table cell.
     */
    private function describeAgent(?string $agent): string
    {
        $agent = (string) $agent;
        if (trim($agent) === '') {
            return 'Unknown client';
        }

        $browser = 'Browser';
        foreach ([
            'Edg/' => 'Edge',
            'OPR/' => 'Opera',
            'Firefox/' => 'Firefox',
            'Chrome/' => 'Chrome',
            'Safari/' => 'Safari',
            'curl/' => 'curl',
            'python-requests/' => 'Python',
        ] as $needle => $label) {
            if (str_contains($agent, $needle)) {
                $browser = $label;
                break;
            }
        }

        $system = 'Unknown system';
        foreach ([
            'Windows' => 'Windows',
            'iPhone' => 'iOS',
            'iPad' => 'iPadOS',
            'Macintosh' => 'macOS',
            'Android' => 'Android',
            'Linux' => 'Linux',
        ] as $needle => $label) {
            if (str_contains($agent, $needle)) {
                $system = $label;
                break;
            }
        }

        return $browser.' on '.$system;
    }

    /**
     * Where each client token was last seen from: the login log entry that issued it when there
     * is one, otherwise the last address its device reported.
     *
     * @param  Collection<int, AuthToken>  $tokens
     * @return array<int, string>
     */
    private function tokenIps(User $user, Collection $tokens): array
    {
        if ($tokens->isEmpty()) {
            return [];
        }

        $ips = [];

        $logIps = LoginLog::query()
            ->whereIn('auth_token_id', $tokens->pluck('id')->all())
            ->orderBy('id')
            ->get(['auth_token_id', 'ip']);

        foreach ($logIps as $log) {
            $ip = trim((string) $log->ip);
            if ($ip !== '') {
                $ips[(int) $log->auth_token_id] = $ip;
            }
        }

        $peers = $tokens->pluck('rustdesk_id')
            ->map(static fn ($id): string => (string) $id)
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();

        if ($peers !== []) {
            $deviceIps = Device::query()
                ->where('user_id', $user->id)
                ->whereIn('rustdesk_id', $peers)
                ->get(['rustdesk_id', 'last_online_ip'])
                ->mapWithKeys(static fn (Device $device): array => [
                    (string) $device->rustdesk_id => (string) $device->last_online_ip,
                ]);

            foreach ($tokens as $token) {
                if (isset($ips[$token->id])) {
                    continue;
                }

                $ip = $deviceIps->get((string) $token->rustdesk_id, '');
                if ($ip !== '') {
                    $ips[$token->id] = $ip;
                }
            }
        }

        return $ips;
    }

    private function consoleSessionsAvailable(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * The session rows of the configured store, on its own connection when one is configured.
     */
    private function sessionTable(): Builder
    {
        $connection = config('session.connection');
        $connection = is_string($connection) && $connection !== '' ? $connection : null;

        return DB::connection($connection)->table((string) config('session.table', 'sessions'));
    }

    /**
     * Session ids are opaque framework-generated strings; anything else cannot match a row and
     * must not be handed to the query builder as a wildcard.
     */
    private function isOpaqueSessionId(string $session): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $session) === 1;
    }

    private function numericKey(string $value): int
    {
        return ctype_digit($value) ? (int) $value : 0;
    }
}
