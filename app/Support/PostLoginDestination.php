<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where a signed-in account belongs once it is authenticated.
 *
 * The administration console (`/admin/*`) is for full administrators and delegated admins;
 * every other account — an ordinary RustDesk client account — gets the self-service area at
 * `/me`. The local/LDAP password sign-in, the interactive SSO sign-in and the post-password
 * second-factor step all resolve their destination here, so the three paths cannot disagree
 * about where a non-administrator lands.
 */
final class PostLoginDestination
{
    /**
     * Whether the account may open the administration console. Mirrors `EnsureAdmin`.
     */
    public static function isConsoleUser(User $user): bool
    {
        return $user->is_admin || $user->adminRoles()->exists();
    }

    /**
     * The signed-in home page for an account.
     */
    public static function homeUrl(User $user): string
    {
        return self::isConsoleUser($user) ? route('admin.dashboard') : route('me.index');
    }

    /**
     * Send the account where it belongs, honouring a previously intended URL only when that URL
     * stays inside the account's own area.
     *
     * A non-administrator must never be handed to an `/admin` destination they would then be
     * bounced out of, and nothing that arrives in the session may redirect them off-site.
     */
    public static function redirect(Request $request, User $user): RedirectResponse
    {
        if (self::isConsoleUser($user)) {
            return redirect()->intended(self::homeUrl($user));
        }

        $intended = $request->session()->pull('url.intended');
        $allowed = self::allowedSelfServiceUrl($intended, $request);

        return redirect()->to($allowed ?? self::homeUrl($user));
    }

    /**
     * The intended value when it points at this application's own `/me` area, as a relative URL;
     * null for anything else.
     */
    public static function allowedSelfServiceUrl(mixed $intended, ?Request $request = null): ?string
    {
        if (! is_string($intended) || $intended === '') {
            return null;
        }

        $parts = parse_url($intended);
        if ($parts === false) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        if ($path !== '/me' && ! str_starts_with($path, '/me/')) {
            return null;
        }

        // A relative path only: no traversal, no scheme-relative form, no backslashes some
        // browsers and proxies normalise into slashes.
        if (str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '//')) {
            return null;
        }

        $host = $parts['host'] ?? null;
        if ($host !== null) {
            if ($request === null || ! hash_equals($request->getHost(), strtolower((string) $host))) {
                return null;
            }

            if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                return null;
            }
        }

        $query = isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '';

        return $path.$query;
    }
}
