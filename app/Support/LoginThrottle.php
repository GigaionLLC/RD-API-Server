<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Shared brute-force bookkeeping for the client API login and the admin console login.
 *
 * Two independent ceilings apply:
 *
 * - Per source: callers are bucketed by IPv4 address, or by IPv6 /64 network, because a single
 *   IPv6 host commonly controls a whole /64 and could otherwise rotate addresses for free.
 * - Per account: failed first-factor attempts are counted per submitted account name across all
 *   sources, so a botnet cannot make unlimited guesses against one account. The ceiling is
 *   checked before any LDAP bind is attempted, so this server can never drive more directory
 *   binds for one account than the ceiling allows (and never more than before this existed).
 *   A successful sign-in clears the counter; the default (20 failures per 15 minutes) leaves a
 *   legitimate user ample room for ordinary typing mistakes.
 *
 * Lockout abuse: because the per-account ceiling counts failures from every source, anyone could
 * otherwise keep a known name (e.g. `admin`) locked out forever. So a source network the account
 * completed a sign-in from recently (same IPv4 /24 or IPv6 /64, within
 * `rustdesk.login.trusted_network_days`) is exempt from the per-account lock. It is still subject
 * to the per-source limits, and every other network still hits the per-account lock.
 */
final class LoginThrottle
{
    /**
     * The limiter bucket for a client address: the address itself for IPv4 (including IPv4-mapped
     * IPv6), and the /64 network prefix for other IPv6 addresses.
     */
    public static function ipBucket(?string $ip): string
    {
        $ip = trim((string) $ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * The "home network" of a client address used for the lockout exemption: the IPv4 /24, or
     * the IPv6 /64 (IPv4-mapped IPv6 is treated as IPv4). Null for anything unparseable.
     */
    public static function networkBucket(?string $ip): ?string
    {
        $bucket = self::ipBucket($ip);
        if (str_ends_with($bucket, '/64')) {
            return $bucket;
        }

        $packed = filter_var($bucket, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? inet_pton($bucket) : false;
        if ($packed === false || strlen($packed) !== 4) {
            return null;
        }

        return inet_ntop(substr($packed, 0, 3)."\0").'/24';
    }

    /**
     * Whether the per-account ceiling currently refuses this account name. When the caller's
     * address is given and belongs to a network the account recently signed in from, the
     * per-account ceiling does not apply (the per-source limits still do).
     */
    public static function accountLocked(string $username, ?string $ip = null): bool
    {
        $max = self::maxAccountFailures();
        if ($max <= 0 || ! RateLimiter::tooManyAttempts(self::accountKey($username), $max)) {
            return false;
        }

        return ! ($ip !== null && self::isTrustedNetwork($username, $ip));
    }

    public static function accountAvailableIn(string $username): int
    {
        return max(1, RateLimiter::availableIn(self::accountKey($username)));
    }

    public static function recordAccountFailure(string $username): void
    {
        if (self::maxAccountFailures() > 0) {
            RateLimiter::hit(self::accountKey($username), self::decaySeconds());
        }
    }

    public static function clearAccount(string $username): void
    {
        RateLimiter::clear(self::accountKey($username));
    }

    /**
     * Remember that this account completed a full sign-in (all factors) from the caller's
     * network. Recorded under every name the account can be submitted as (username, email,
     * and the name actually typed), because the per-account ceiling is keyed by submitted name.
     */
    public static function rememberSuccessfulSignIn(User $user, ?string $ip, ?string $submittedName = null): void
    {
        $days = self::trustedNetworkDays();
        $network = self::networkBucket($ip);
        if ($days <= 0 || $network === null) {
            return;
        }

        $names = array_filter([
            (string) $user->username,
            (string) $user->email,
            (string) $submittedName,
        ], static fn (string $name): bool => trim($name) !== '');

        foreach (array_unique(array_map(self::normalize(...), $names)) as $name) {
            Cache::put(self::trustKey($name, $network), true, now()->addDays($days));
        }
    }

    public static function isTrustedNetwork(string $username, ?string $ip): bool
    {
        $network = self::networkBucket($ip);
        if (self::trustedNetworkDays() <= 0 || $network === null) {
            return false;
        }

        return Cache::get(self::trustKey(self::normalize($username), $network)) === true;
    }

    private static function normalize(string $username): string
    {
        return mb_strtolower(trim($username));
    }

    private static function accountKey(string $username): string
    {
        return 'rd-login-account:'.hash('sha256', self::normalize($username));
    }

    private static function trustKey(string $normalizedName, string $network): string
    {
        return 'rd-login-trusted-net:'.hash('sha256', $normalizedName."\0".$network);
    }

    private static function maxAccountFailures(): int
    {
        return max(0, (int) config('rustdesk.login.account_max_failures', 20));
    }

    private static function decaySeconds(): int
    {
        return max(1, (int) config('rustdesk.login.account_decay_minutes', 15)) * 60;
    }

    private static function trustedNetworkDays(): int
    {
        return max(0, (int) config('rustdesk.login.trusted_network_days', 30));
    }
}
