<?php

namespace App\Providers;

use App\Support\ConcurrencyLimitedHasher;
use App\Support\HashingConcurrency;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

/**
 * Caps how many argon2id operations run at once (App\Support\HashingConcurrency).
 *
 * The limit is bound as a singleton and applied by decorating the `hash` service and
 * `hash.driver`, which is what every password path in the application resolves — see
 * ConcurrencyLimitedHasher for why that is the one place to do it.
 */
class HashingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HashingConcurrency::class, function ($app): HashingConcurrency {
            $config = (array) $app['config']->get('hashing.concurrency', []);
            $storeName = (string) ($config['store'] ?? '');
            if ($storeName === '') {
                $storeName = (string) $app['config']->get('cache.default');
            }

            /** @var Repository $store */
            $store = Cache::store($storeName);
            $locks = $store->getStore();

            return new HashingConcurrency(
                $locks instanceof LockProvider ? $locks : null,
                max(1, (int) ($config['max'] ?? 1)),
                max(0.0, (float) ($config['wait_seconds'] ?? 0)),
            );
        });
    }

    public function boot(): void
    {
        if (! (bool) $this->app['config']->get('hashing.concurrency.enabled', true)) {
            return;
        }

        $decorate = fn (Hasher $hasher): ConcurrencyLimitedHasher => $hasher instanceof ConcurrencyLimitedHasher
            ? $hasher
            : new ConcurrencyLimitedHasher($hasher, $this->app->make(HashingConcurrency::class));

        $this->app->extend('hash', fn ($manager) => $decorate($manager));
        $this->app->extend('hash.driver', fn ($driver) => $decorate($driver));
    }
}
