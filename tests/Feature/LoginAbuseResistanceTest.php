<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\VerifyCode;
use App\Services\TwoFactorService;
use App\Support\LoginThrottle;
use App\Support\SecondFactorBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Lockout abuse (a stranger must not be able to lock the real admin out) and the shared,
 * count-before-check second-factor attempt budget.
 */
class LoginAbuseResistanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'username' => 'admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
            'is_admin' => true, 'email' => 'admin@example.test',
        ]);
    }

    private function totpUser(): User
    {
        return $this->user([
            'username' => 'totp-admin',
            'email' => 'totp@example.test',
            'login_verify' => User::LOGIN_VERIFY_TOTP,
            'two_factor_enabled' => true,
            'two_factor_secret' => app(TwoFactorService::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function apiLogin(string $ip, string $password, string $username = 'admin', array $extra = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', $extra + ['username' => $username, 'password' => $password, 'id' => 'd', 'uuid' => 'u']);
    }

    private function lockOutFromStrangers(string $username = 'admin'): void
    {
        // 20 failures from 20 different addresses in a network the admin never used.
        for ($i = 1; $i <= 20; $i++) {
            $this->apiLogin('198.51.100.'.$i, 'wrong', $username)->assertOk();
        }
        $this->assertTrue(LoginThrottle::accountLocked($username, '198.51.100.250'));
    }

    private function totpCode(User $user): string
    {
        return app(TwoFactorService::class)->currentCode((string) $user->fresh()->two_factor_secret);
    }

    private function exhaustSecondFactorBudget(User $user): void
    {
        // Simulates N concurrent attempts that have already been counted.
        $max = (int) config('rustdesk.login.second_factor_max_attempts');
        for ($i = 0; $i < $max; $i++) {
            RateLimiter::hit(SecondFactorBudget::key($user), 900);
        }
    }

    // --- Network buckets ---------------------------------------------------------------------

    public function test_network_bucket_is_ipv4_24_and_ipv6_64(): void
    {
        $this->assertSame('203.0.113.0/24', LoginThrottle::networkBucket('203.0.113.77'));
        $this->assertSame('203.0.113.0/24', LoginThrottle::networkBucket('::ffff:203.0.113.9'));
        $this->assertSame('2001:db8:1:2::/64', LoginThrottle::networkBucket('2001:db8:1:2:ffff::1'));
        $this->assertNull(LoginThrottle::networkBucket('not-an-ip'));
        $this->assertNull(LoginThrottle::networkBucket(null));
    }

    // --- Lockout abuse -------------------------------------------------------------------------

    public function test_attacker_cannot_lock_the_admin_out_of_a_network_they_signed_in_from(): void
    {
        $this->user();
        $this->apiLogin('192.0.2.10', 'secret12345')->assertOk()->assertJsonStructure(['access_token']);

        $this->lockOutFromStrangers();

        // The attacker (and any other network) is still refused, even with the right password.
        $this->apiLogin('198.51.100.200', 'secret12345')->assertStatus(429);
        $this->apiLogin('203.0.113.5', 'secret12345')->assertStatus(429);

        // The admin's own network (/24) still gets in, from another host in it too.
        $this->apiLogin('192.0.2.77', 'secret12345')->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_console_login_from_a_known_network_survives_a_lockout_attack(): void
    {
        $this->user();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->post('/admin/login', ['username' => 'admin', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));
        $this->post('/admin/logout');
        $this->assertGuest();

        $this->lockOutFromStrangers();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->post('/admin/login', ['username' => 'admin', 'password' => 'secret12345'])
            ->assertSessionHasErrors('username');
        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.200'])
            ->post('/admin/login', ['username' => 'admin', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_trust_is_recorded_for_the_email_alias_and_ipv6_64(): void
    {
        $this->user();
        $this->apiLogin('2001:db8:aa:bb::1', 'secret12345')->assertOk()->assertJsonStructure(['access_token']);

        $this->lockOutFromStrangers('admin@example.test');

        $this->apiLogin('2001:db8:aa:cc::1', 'secret12345', 'admin@example.test')->assertStatus(429);
        $this->apiLogin('2001:db8:aa:bb:1234::99', 'secret12345', 'admin@example.test')
            ->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_a_password_only_step_does_not_trust_the_network(): void
    {
        $user = $this->totpUser();

        // Correct password, but the second factor is never completed.
        $this->apiLogin('192.0.2.10', 'secret12345', 'totp-admin')->assertOk()->assertJsonPath('tfa_type', 'tfa_check');

        $this->assertFalse(LoginThrottle::isTrustedNetwork($user->username, '192.0.2.10'));
    }

    public function test_trust_expires_and_can_be_disabled(): void
    {
        $this->user();
        $this->apiLogin('192.0.2.10', 'secret12345')->assertOk();
        $this->assertTrue(LoginThrottle::isTrustedNetwork('admin', '192.0.2.99'));

        config()->set('rustdesk.login.trusted_network_days', 0);
        $this->assertFalse(LoginThrottle::isTrustedNetwork('admin', '192.0.2.99'));

        config()->set('rustdesk.login.trusted_network_days', 30);
        $this->travel(31)->days();
        $this->assertFalse(LoginThrottle::isTrustedNetwork('admin', '192.0.2.99'));
    }

    // --- Second-factor budget ----------------------------------------------------------------

    public function test_exhausted_budget_refuses_a_valid_code_on_the_client_bound_challenge_before_checking_it(): void
    {
        $user = $this->totpUser();
        $secret = $this->apiLogin('192.0.2.10', 'secret12345', 'totp-admin', ['id' => 'dev', 'uuid' => 'uu'])
            ->assertOk()->json('secret');
        $this->exhaustSecondFactorBudget($user);

        $code = $this->totpCode($user);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->postJson('/api/login', [
            'username' => 'totp-admin', 'id' => 'dev', 'uuid' => 'uu', 'type' => 'email_code',
            'verificationCode' => $code, 'tfaCode' => $code, 'secret' => $secret,
        ])->assertOk()->assertJsonPath('error', 'Wrong or expired verification code');

        // The code was never evaluated: its time step is not claimed and no token exists.
        $this->assertNull($user->fresh()->two_factor_last_counter);
        $this->assertSame(0, AuthToken::count());
        $this->assertSame(VerifyCode::STATUS_ACTIVE, VerifyCode::where('user_id', $user->id)->value('status'));
    }

    public function test_exhausted_budget_refuses_the_one_request_client_path(): void
    {
        $user = $this->totpUser();
        $this->exhaustSecondFactorBudget($user);

        $this->apiLogin('192.0.2.10', 'secret12345', 'totp-admin', ['tfaCode' => $this->totpCode($user)])
            ->assertStatus(429)->assertJsonStructure(['error']);

        $this->assertNull($user->fresh()->two_factor_last_counter);
        $this->assertSame(0, AuthToken::count());
    }

    public function test_exhausted_budget_refuses_the_console_challenge(): void
    {
        $user = $this->totpUser();

        $this->post('/admin/login', ['username' => 'totp-admin', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.2fa.challenge'));
        $this->withCookie((string) config('session.cookie'), session()->getId());
        $this->exhaustSecondFactorBudget($user);

        $this->post(route('admin.2fa.challenge.verify'), ['code' => $this->totpCode($user)])
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username');

        $this->assertGuest();
        $this->assertNull($user->fresh()->two_factor_last_counter);
    }

    public function test_budget_is_shared_between_client_api_and_console(): void
    {
        config()->set('rustdesk.login.second_factor_max_attempts', 3);
        $user = $this->totpUser();

        // Three wrong codes over the client API (each one-request attempt counts once).
        for ($i = 0; $i < 3; $i++) {
            $this->apiLogin('192.0.2.'.(10 + $i), 'secret12345', 'totp-admin', ['tfaCode' => '000000'])->assertOk();
        }

        // The console challenge now refuses even the right code.
        $this->post('/admin/login', ['username' => 'totp-admin', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.2fa.challenge'));
        $this->withCookie((string) config('session.cookie'), session()->getId());
        $this->post(route('admin.2fa.challenge.verify'), ['code' => $this->totpCode($user)])
            ->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_concurrent_attempts_never_exceed_the_budget(): void
    {
        config()->set('rustdesk.login.second_factor_max_attempts', 5);
        $user = $this->totpUser();

        // Each consume() is one atomic increment: of 50 "parallel" attempts only 5 get through.
        $allowed = 0;
        for ($i = 0; $i < 50; $i++) {
            $allowed += SecondFactorBudget::consume($user) ? 1 : 0;
        }
        $this->assertSame(5, $allowed);
    }

    public function test_requests_without_a_genuine_challenge_do_not_burn_the_budget(): void
    {
        $user = $this->totpUser();

        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($i + 1)])->postJson('/api/login', [
                'username' => 'totp-admin', 'id' => 'dev', 'uuid' => 'uu', 'type' => 'email_code',
                'verificationCode' => '123456', 'tfaCode' => '123456', 'secret' => str_repeat('a', 64),
            ])->assertOk();
        }

        $this->assertSame(0, RateLimiter::attempts(SecondFactorBudget::key($user)));
    }

    public function test_a_successful_second_factor_resets_the_budget(): void
    {
        $user = $this->totpUser();
        RateLimiter::hit(SecondFactorBudget::key($user), 900);

        $this->apiLogin('192.0.2.10', 'secret12345', 'totp-admin', ['tfaCode' => $this->totpCode($user)])
            ->assertOk()->assertJsonStructure(['access_token']);

        $this->assertSame(0, RateLimiter::attempts(SecondFactorBudget::key($user)));
    }
}
