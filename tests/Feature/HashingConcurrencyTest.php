<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ConcurrencyLimitedHasher;
use App\Support\HashingBusyException;
use App\Support\HashingConcurrency;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The cap on concurrent argon2id operations.
 *
 * Argon2id is expensive on purpose — 64 MiB per operation at the default settings — so a sign-in
 * burst multiplies into gigabytes and the OOM killer takes the console down. These tests pin both
 * halves of the behaviour: the semaphore refuses to exceed its slots, and the refusal reaches the
 * user as "try again" rather than a stack trace or a silent bypass.
 */
class HashingConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function limiter(int $slots = 1, float $wait = 0.1): HashingConcurrency
    {
        return new HashingConcurrency(Cache::store('file')->getStore(), $slots, $wait);
    }

    public function test_the_last_free_slot_can_be_taken_and_the_next_call_is_refused(): void
    {
        Cache::store('file')->clear();

        $lock = Cache::store('file')->lock('hash:slot:0', 30);
        $this->assertTrue($lock->get(), 'The slot lock could not be taken for the test.');

        try {
            $this->expectException(HashingBusyException::class);
            $this->limiter(slots: 1, wait: 0.05)->run(fn (): string => 'hashed');
        } finally {
            $lock->release();
        }
    }

    public function test_a_slot_is_released_after_the_operation_and_freed_after_a_failure(): void
    {
        Cache::store('file')->clear();
        $limiter = $this->limiter(slots: 1, wait: 0.05);

        $this->assertSame('first', $limiter->run(fn (): string => 'first'));

        try {
            $limiter->run(static function (): void {
                throw new \RuntimeException('hash exploded');
            });
        } catch (\RuntimeException) {
            // Expected: the slot has to be released even when the operation throws.
        }

        $this->assertSame('after-failure', $limiter->run(fn (): string => 'after-failure'));
    }

    public function test_a_store_without_lock_support_runs_unprotected_instead_of_failing(): void
    {
        // The array store is what the test environment uses; it cannot lock. Refusing to hash
        // would break every deployment that swaps its cache driver, so the cap is skipped.
        $limiter = new HashingConcurrency(null, 1, 0.05);

        $this->assertSame('ok', $limiter->run(fn (): string => 'ok'));
    }

    public function test_the_hash_service_is_wrapped_and_still_round_trips(): void
    {
        $driver = Hash::driver();

        $this->assertInstanceOf(ConcurrencyLimitedHasher::class, $driver);

        $hash = Hash::make('correct horse battery staple');
        $this->assertTrue(Hash::check('correct horse battery staple', $hash));
        $this->assertFalse(Hash::check('wrong', $hash));
    }

    public function test_the_client_login_answers_429_when_no_slot_is_free(): void
    {
        Cache::store('file')->clear();

        // The account is created first: storing a password hashes it, which would itself need a
        // slot while the semaphore is exhausted.
        User::create([
            'username' => 'busy-user', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);

        // Exhaust the semaphore from another request's point of view.
        $lock = Cache::store('file')->lock('hash:slot:0', 30);
        $this->assertTrue($lock->get());

        $this->app->instance(HashingConcurrency::class, new HashingConcurrency(Cache::store('file')->getStore(), 1, 0.0));
        $this->forgetResolvedHasher();

        try {
            $response = $this->postJson('/api/login', ['username' => 'busy-user', 'password' => 'secret12345']);

            $response->assertStatus(429);
            $this->assertStringContainsString('try again in a moment', strtolower((string) $response->json('error')));
        } finally {
            $lock->release();
        }
    }

    public function test_the_console_login_redirects_back_with_the_same_message(): void
    {
        Cache::store('file')->clear();

        User::create([
            'username' => 'busy-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);

        $lock = Cache::store('file')->lock('hash:slot:0', 30);
        $this->assertTrue($lock->get());

        $this->app->instance(HashingConcurrency::class, new HashingConcurrency(Cache::store('file')->getStore(), 1, 0.0));
        $this->forgetResolvedHasher();

        try {
            $response = $this->post('/admin/login', ['username' => 'busy-admin', 'password' => 'secret12345']);

            $response->assertRedirect();
            $response->assertSessionHasErrors('username');
            $errors = session('errors');
            $this->assertStringContainsString(
                'Too many sign-ins',
                is_array($errors) ? (string) json_encode($errors) : (string) $errors,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Rebuild the hash service with the limiter this test bound.
     *
     * `$this->app->forgetInstance()` is not enough: the `Hash` facade holds its own resolved copy
     * (which an earlier test in the same process filled in with the lock-less array store), so the
     * facade has to forget it too or the request would use the old, uncapped hasher.
     */
    private function forgetResolvedHasher(): void
    {
        $this->app->forgetInstance('hash');
        $this->app->forgetInstance('hash.driver');
        $this->app->forgetInstance(Hasher::class);
        Facade::clearResolvedInstance('hash');
        Facade::clearResolvedInstance('hash.driver');
    }

    public function test_the_limiter_runs_unprotected_when_it_has_no_slots(): void
    {
        $this->assertSame(4, (int) config('hashing.concurrency.max'));
        $this->assertTrue((bool) config('hashing.concurrency.enabled'));

        $zero = new HashingConcurrency(null, 0, 0.0);
        $this->assertSame(0, $zero->maxSlots());
        // With no slots configured the limiter still runs the operation rather than deadlocking.
        $this->assertSame('x', $zero->run(fn (): string => 'x'));
    }

    public function test_the_hasher_contract_still_resolves_to_a_working_hasher(): void
    {
        // Anything that type-hints the contract gets the capped driver, not a broken binding.
        $hasher = $this->app->make(Hasher::class);

        $this->assertInstanceOf(ConcurrencyLimitedHasher::class, $hasher);
        $this->assertTrue($hasher->check('secret12345', $hasher->make('secret12345')));
    }
}
