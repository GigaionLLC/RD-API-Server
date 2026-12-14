<?php

namespace App\Support;

use Illuminate\Contracts\Hashing\Hasher;
use SensitiveParameter;

/**
 * A hasher that runs `make` and `check` through the concurrency semaphore.
 *
 * It wraps whatever the application's hash manager resolves, so the cap applies to every path
 * that hashes or verifies a password: the console login (`Auth::attempt`), the client API login,
 * the password reset forms, the CLI account commands and the legacy-hash upgrade. Wrapping the
 * one service instead of editing every call site is also what keeps a new call site from
 * silently bypassing the cap.
 *
 * `needsRehash` and `info` pass straight through: they read `password_get_info` and cost
 * nothing, so making a burst queue for them would add latency without protecting anything.
 */
final class ConcurrencyLimitedHasher implements Hasher
{
    public function __construct(
        private readonly Hasher $inner,
        private readonly HashingConcurrency $limiter,
    ) {}

    /**
     * @param  string  $value
     * @param  array<string, mixed>  $options
     */
    public function make(#[SensitiveParameter] $value, array $options = []): string
    {
        return (string) $this->limiter->run(fn (): string => (string) $this->inner->make($value, $options));
    }

    /**
     * @param  string  $value
     * @param  string|null  $hashedValue
     * @param  array<string, mixed>  $options
     */
    public function check(#[SensitiveParameter] $value, $hashedValue, array $options = []): bool
    {
        return (bool) $this->limiter->run(fn (): bool => (bool) $this->inner->check($value, $hashedValue, $options));
    }

    /**
     * @param  string  $hashedValue
     * @param  array<string, mixed>  $options
     */
    public function needsRehash($hashedValue, array $options = []): bool
    {
        return (bool) $this->inner->needsRehash($hashedValue, $options);
    }

    /**
     * @param  string  $hashedValue
     * @return array<string, mixed>
     */
    public function info($hashedValue): array
    {
        return (array) $this->inner->info($hashedValue);
    }

    /**
     * Resolve another driver (the wrapped service is the hash manager) to a limited hasher too,
     * so `Hash::driver('bcrypt')` cannot hand out an uncapped one.
     */
    public function driver(?string $name = null): Hasher
    {
        $driver = $this->inner->driver($name);

        return $driver === $this->inner ? $this : new self($driver, $this->limiter);
    }

    /**
     * Everything else the manager offers (extend, forgetDrivers, …) is forwarded untouched.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
