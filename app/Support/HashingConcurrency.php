<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Log;

/**
 * A semaphore over the cache lock store, so only N argon2id operations run at once.
 *
 * Argon2id is deliberately expensive: at the shipped settings (`ARGON_MEMORY=65536`,
 * `ARGON_TIME=4`) one hash costs 64 MiB and a few hundred milliseconds. That is the point — it
 * is what makes an offline guess slow — but it also means a sign-in burst multiplies into
 * gigabytes. Fifty simultaneous logins are 3.2 GiB of transient allocations on a host that was
 * sized for a web app, and the OOM killer takes the whole console down, not just the burst.
 *
 * The cap is a checked-out slot per operation, held in the cache store as a lock
 * (`hash:slot:0` … `hash:slot:N-1`, each with an expiry so a crashed request cannot leak a slot
 * forever). A request that cannot get one waits with a short backoff until `wait_seconds`,
 * then fails with HashingBusyException instead of piling on. Failing is the point: running the
 * hash anyway under sustained overload is exactly the memory spike this exists to prevent, and
 * the caller has a cheap, honest answer for the user — "try again in a moment".
 *
 * A cache store without lock support (the `array` store, typically in tests) is honoured by
 * running unprotected and saying so once, so a deployment cannot be broken by a cache driver
 * change it did not ask for.
 */
final class HashingConcurrency
{
    /** Slot lock lifetime: longer than any sane hash, short enough to self-heal after a crash. */
    private const LOCK_TTL_SECONDS = 30;

    /** Pause between attempts to take a slot. */
    private const BACKOFF_MICROSECONDS = 15_000;

    public function __construct(
        private readonly ?LockProvider $locks,
        private readonly int $maxSlots,
        private readonly float $waitSeconds,
    ) {}

    /**
     * Run $operation holding one slot. Throws HashingBusyException when none frees up in time.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function run(Closure $operation): mixed
    {
        if ($this->locks === null || $this->maxSlots < 1) {
            if ($this->locks === null) {
                Log::debug('Password hashing runs without a concurrency cap: the cache store does not support locks.');
            }

            return $operation();
        }

        $deadline = microtime(true) + max(0.0, $this->waitSeconds);

        do {
            for ($slot = 0; $slot < $this->maxSlots; $slot++) {
                $lock = $this->locks->lock('hash:slot:'.$slot, self::LOCK_TTL_SECONDS);

                if (! $lock->get()) {
                    continue;
                }

                try {
                    return $operation();
                } finally {
                    $lock->release();
                }
            }

            usleep(self::BACKOFF_MICROSECONDS);
        } while (microtime(true) < $deadline);

        throw new HashingBusyException(
            'Too many sign-ins are being processed right now. Try again in a moment.',
        );
    }

    public function maxSlots(): int
    {
        return $this->maxSlots;
    }
}
