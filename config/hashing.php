<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Hash Driver
    |--------------------------------------------------------------------------
    |
    | Argon2id is used for every newly stored password. Bcrypt remains readable
    | only so legacy hashes can be upgraded after a successful local login.
    |
    */

    'driver' => 'argon2id',

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        // Cross-algorithm verification is required while legacy bcrypt hashes exist.
        'verify' => env('HASH_VERIFY', false),
        // Prevent silent 72-byte truncation if code explicitly selects this legacy driver.
        'limit' => 72,
    ],

    'argon' => [
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 1),
        'time' => env('ARGON_TIME', 4),
        // password_verify safely identifies the encoded algorithm. Requiring Argon here
        // would reject existing bcrypt credentials before they can be upgraded.
        'verify' => env('HASH_VERIFY', false),
    ],

    // The application performs a compare-and-swap upgrade after successful local logins.
    // Laravel's automatic save can overwrite a concurrent real password replacement.
    'rehash_on_login' => false,

    /*
     * How many argon2id hash/verify operations may run at once.
     *
     * Argon2id allocates `memory` KiB per concurrent operation (64 MiB at the default), so the
     * cap is what keeps a sign-in burst from allocating gigabytes. Four slots is ~256 MiB of
     * transient work at the default settings while still serving ~40 sign-ins per second, which
     * is far above what a console login page needs. Requests that cannot take a slot wait up to
     * `wait_seconds`, then get "try again in a moment" instead of hashing anyway — see
     * App\Support\HashingConcurrency for the full reasoning.
     *
     * Slots live in the cache store as locks. A store without lock support (array) runs
     * unprotected and logs that at debug level; point `store` at a lock-capable one (database,
     * file, redis) to keep the cap in a deployment that swaps its cache driver.
     */
    'concurrency' => [
        'enabled' => (bool) env('HASH_CONCURRENCY_ENABLED', true),
        'max' => max(1, (int) env('HASH_CONCURRENCY_MAX', 4)),
        'wait_seconds' => max(0.0, (float) env('HASH_CONCURRENCY_WAIT_SECONDS', 5)),
        // Empty means "the default cache store".
        'store' => env('HASH_CONCURRENCY_STORE', ''),
    ],
];
