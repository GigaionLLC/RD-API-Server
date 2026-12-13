<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One per-user attempt budget for second-factor codes (TOTP, recovery codes and emailed login
 * codes), shared by the admin console challenge and the client API 2FA step.
 *
 * The attempt is counted atomically BEFORE the code is checked (RateLimiter::hit is an atomic
 * cache increment that returns the new count), so concurrent requests each receive a distinct
 * count and no more than the budget can ever reach the code check — racing many guesses in
 * parallel gains nothing. A successful verification resets the budget.
 */
final class SecondFactorBudget
{
    /**
     * Count one attempt for the user and report whether it is within the budget. Call this
     * before verifying the code; on false, refuse without checking the code.
     */
    public static function consume(User $user): bool
    {
        $max = self::maxAttempts();
        if ($max <= 0) {
            return true;
        }

        return RateLimiter::hit(self::key($user), self::decaySeconds()) <= $max;
    }

    public static function clear(User $user): void
    {
        RateLimiter::clear(self::key($user));
    }

    public static function availableIn(User $user): int
    {
        return max(1, RateLimiter::availableIn(self::key($user)));
    }

    public static function key(User $user): string
    {
        return 'rd-2fa-budget:'.$user->getKey();
    }

    private static function maxAttempts(): int
    {
        return max(0, (int) config('rustdesk.login.second_factor_max_attempts', 10));
    }

    private static function decaySeconds(): int
    {
        return max(1, (int) config('rustdesk.login.second_factor_decay_minutes', 15)) * 60;
    }
}
