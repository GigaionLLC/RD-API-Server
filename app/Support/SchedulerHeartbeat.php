<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Proof that the scheduler cron is running, kept in the cache.
 *
 * Laravel records nothing when `schedule:run` executes, so a deployment whose cron was never
 * installed looks identical to an idle one: no error, no lag, and the first symptom is a device
 * that never goes offline. A scheduled closure bumps this timestamp every minute; the dashboard
 * reads it and says plainly whether the scheduler is alive.
 *
 * The key is shared with any other component that wants the same answer, and the value is an
 * ISO-8601 string so it stays readable in a cache dump.
 */
final class SchedulerHeartbeat
{
    /** Cache key holding the last completed scheduler tick. */
    public const CACHE_KEY = 'scheduler:last-run';

    /** How long the stamp is kept: a week, so a stopped scheduler is still visible. */
    private const TTL_SECONDS = 604800;

    public function record(?Carbon $at = null): void
    {
        Cache::put(self::CACHE_KEY, ($at ?? Carbon::now())->toIso8601String(), self::TTL_SECONDS);
    }

    public function lastRunAt(): ?Carbon
    {
        $value = Cache::get(self::CACHE_KEY);

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
