<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\OauthProvider;
use App\Models\User;
use App\Models\UserThird;
use App\Services\OidcDnsResolver;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Every console and client sign-in attempt writes one `login_logs` row: success or failure,
 * method, attempted name (truncated), user id when known, IP, user agent and a short reason. The
 * password never reaches the table.
 */
class LoginAttemptLogTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'secret12345';

    private function admin(array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => 'admin', 'password' => self::PASSWORD,
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ], $overrides));
    }

    private function onlyLog(): LoginLog
    {
        $this->assertSame(1, LoginLog::count(), 'exactly one attempt row expected');

        return LoginLog::firstOrFail();
    }

    private function assertNoPasswordStored(string $password): void
    {
        foreach (LoginLog::all() as $row) {
            foreach ($row->getAttributes() as $value) {
                $this->assertFalse(is_string($value) && str_contains($value, $password), 'password leaked into login_logs');
            }
        }
    }

    // --- Admin console: password ------------------------------------------------------------

    public function test_console_password_success_is_recorded(): void
    {
        $admin = $this->admin();

        $this->withHeader('User-Agent', 'TestBrowser/1.0')
            ->post('/admin/login', ['username' => 'admin', 'password' => self::PASSWORD])
            ->assertRedirect(route('admin.dashboard'));

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_SUCCESS, $log->status);
        $this->assertSame(LoginLog::METHOD_PASSWORD, $log->method);
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('admin', $log->username);
        $this->assertSame(LoginLog::CLIENT_CONSOLE, $log->client);
        $this->assertSame('127.0.0.1', $log->ip);
        $this->assertSame('TestBrowser/1.0', $log->user_agent);
        $this->assertNull($log->failure_reason);
    }

    public function test_console_wrong_password_records_failure_with_user_id_and_no_password(): void
    {
        $admin = $this->admin();

        $this->post('/admin/login', ['username' => 'admin', 'password' => 'Wr0ngPassw0rd!'])
            ->assertSessionHasErrors('username');

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_FAILURE, $log->status);
        $this->assertSame('invalid_credentials', $log->failure_reason);
        $this->assertSame($admin->id, $log->user_id);
        $this->assertNoPasswordStored('Wr0ngPassw0rd!');
    }

    public function test_console_unknown_user_records_failure_with_same_reason_and_no_user(): void
    {
        $this->admin();

        $this->post('/admin/login', ['username' => 'nobody', 'password' => 'Wr0ngPassw0rd!'])
            ->assertSessionHasErrors(['username' => 'Invalid username or password.']);

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_FAILURE, $log->status);
        // Same reason as a wrong password for a real account: the row shape gives no oracle.
        $this->assertSame('invalid_credentials', $log->failure_reason);
        $this->assertNull($log->user_id);
        $this->assertSame('nobody', $log->username);
    }

    public function test_attempted_name_and_user_agent_are_truncated_and_cleaned(): void
    {
        $this->admin();

        $this->withHeader('User-Agent', str_repeat('A', 600))
            ->post('/admin/login', ['username' => "evil\x01".str_repeat('n', 300), 'password' => 'whatever-pass']);

        $log = $this->onlyLog();
        $this->assertSame(100, mb_strlen((string) $log->username));
        $this->assertStringNotContainsString("\x01", (string) $log->username);
        $this->assertSame(255, mb_strlen((string) $log->user_agent));
    }

    public function test_console_throttled_attempts_are_recorded_once_per_window(): void
    {
        $this->admin();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['username' => 'admin', 'password' => 'wrong-'.$i]);
        }
        $this->assertSame(5, LoginLog::where('failure_reason', 'invalid_credentials')->count());

        for ($i = 0; $i < 10; $i++) {
            $this->post('/admin/login', ['username' => 'admin', 'password' => 'wrong-again']);
        }

        $this->assertSame(1, LoginLog::where('failure_reason', 'throttled')->count());
    }

    public function test_console_non_admin_sign_in_is_recorded_as_success(): void
    {
        // Since the self-service area exists, a client account signing in here is not a failure:
        // it lands on `/me`. The attempt is still recorded, now as a completed sign-in.
        $user = User::create(['username' => 'plain', 'password' => self::PASSWORD, 'status' => User::STATUS_NORMAL]);

        $this->post('/admin/login', ['username' => 'plain', 'password' => self::PASSWORD])
            ->assertRedirect(route('me.index'));

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_SUCCESS, $log->status);
        $this->assertSame($user->id, $log->user_id);
        $this->assertNull($log->failure_reason);
    }

    // --- Admin console: second factor ------------------------------------------------------

    public function test_console_totp_challenge_records_failure_then_success(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        $admin = $this->admin([
            'two_factor_enabled' => true, 'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(), 'login_verify' => User::LOGIN_VERIFY_TOTP,
        ]);

        $this->post('/admin/login', ['username' => 'admin', 'password' => self::PASSWORD])
            ->assertRedirect(route('admin.2fa.challenge'));
        // The correct password alone is not a completed sign-in.
        $this->assertSame(0, LoginLog::count());

        $this->withCookie((string) config('session.cookie'), session()->getId());
        $this->post(route('admin.2fa.challenge.verify'), ['code' => '000000'])
            ->assertRedirect(route('admin.login'));

        $failure = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_FAILURE, $failure->status);
        $this->assertSame(LoginLog::METHOD_TOTP, $failure->method);
        $this->assertSame('invalid_code', $failure->failure_reason);
        $this->assertSame($admin->id, $failure->user_id);

        $this->post('/admin/login', ['username' => 'admin', 'password' => self::PASSWORD]);
        $this->withCookie((string) config('session.cookie'), session()->getId());
        $this->post(route('admin.2fa.challenge.verify'), ['code' => $twoFactor->currentCode($secret)])
            ->assertRedirect(route('admin.dashboard'));

        $success = LoginLog::where('status', LoginLog::STATUS_SUCCESS)->sole();
        $this->assertSame(LoginLog::METHOD_TOTP, $success->method);
        $this->assertSame($admin->id, $success->user_id);
    }

    public function test_console_challenge_post_without_pending_login_is_recorded(): void
    {
        $this->post(route('admin.2fa.challenge.verify'), ['code' => '123456'])
            ->assertRedirect(route('admin.login'));

        $log = $this->onlyLog();
        $this->assertSame('challenge_expired', $log->failure_reason);
        $this->assertNull($log->user_id);
    }

    // --- Admin console: SSO ----------------------------------------------------------------

    private function ssoProvider(): void
    {
        OauthProvider::create([
            'op' => 'keycloak', 'type' => 'oidc', 'client_id' => 'rustdesk',
            'client_secret' => 'shh', 'scopes' => 'openid,profile,email',
            'issuer' => 'https://kc.example.com/realms/test',
            'auto_register' => false, 'pkce_enable' => false, 'pkce_method' => 'S256',
            'enabled' => true,
        ]);
        $this->mock(OidcDnsResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->andReturn(['8.8.8.8']);
        });
        Http::fake([
            'kc.example.com/realms/test/.well-known/openid-configuration' => Http::response([
                'issuer' => 'https://kc.example.com/realms/test',
                'authorization_endpoint' => 'https://kc.example.com/auth',
                'token_endpoint' => 'https://kc.example.com/token',
                'userinfo_endpoint' => 'https://kc.example.com/userinfo',
            ], 200),
            'kc.example.com/token' => Http::response(['access_token' => 'tok'], 200),
            'kc.example.com/userinfo' => Http::response([
                'sub' => 'kc-123', 'email' => 'admin@example.com',
                'preferred_username' => 'kcadmin', 'email_verified' => true, 'name' => 'KC Admin',
            ], 200),
        ]);
    }

    public function test_console_sso_success_is_recorded(): void
    {
        $this->ssoProvider();
        $admin = $this->admin(['username' => 'kcadmin']);
        UserThird::create([
            'user_id' => $admin->id, 'op' => 'keycloak', 'open_id' => 'kc-123', 'type' => 'oidc',
            'username' => 'kcadmin', 'email' => 'admin@example.com',
        ]);

        $this->withSession(['admin_sso' => ['state' => 'st4te', 'op' => 'keycloak', 'remember' => false]])
            ->get(route('admin.sso.callback', ['op' => 'keycloak', 'state' => 'st4te', 'code' => 'abc']))
            ->assertRedirect(route('admin.dashboard'));

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_SUCCESS, $log->status);
        $this->assertSame(LoginLog::METHOD_SSO, $log->method);
        $this->assertSame(LoginLog::TYPE_OAUTH, $log->type);
        $this->assertSame($admin->id, $log->user_id);
    }

    public function test_console_sso_bad_state_and_unlinked_identity_are_recorded(): void
    {
        $this->ssoProvider();

        $this->withSession(['admin_sso' => ['state' => 'st4te', 'op' => 'keycloak', 'remember' => false]])
            ->get(route('admin.sso.callback', ['op' => 'keycloak', 'state' => 'forged', 'code' => 'abc']))
            ->assertRedirect(route('admin.login'));
        $this->assertSame('sso_state_invalid', $this->onlyLog()->failure_reason);

        $this->withSession(['admin_sso' => ['state' => 'st4te', 'op' => 'keycloak', 'remember' => false]])
            ->get(route('admin.sso.callback', ['op' => 'keycloak', 'state' => 'st4te', 'code' => 'abc']))
            ->assertRedirect(route('admin.login'));

        $this->assertSame(1, LoginLog::where('failure_reason', 'sso_not_linked')->where('method', LoginLog::METHOD_SSO)->count());
    }

    // --- Client /api/login -----------------------------------------------------------------

    private function clientLogin(array $body)
    {
        return $this->withHeader('User-Agent', 'RustDesk/1.4')->postJson('/api/login', $body + [
            'id' => '123456789', 'uuid' => 'dXVpZA==',
            'deviceInfo' => ['os' => 'windows', 'type' => 'client', 'name' => 'pc'],
        ]);
    }

    public function test_client_success_records_token_device_and_platform(): void
    {
        $user = User::create(['username' => 'alice', 'password' => self::PASSWORD, 'status' => User::STATUS_NORMAL]);

        $this->clientLogin(['username' => 'alice', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonStructure(['access_token']);

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::STATUS_SUCCESS, $log->status);
        $this->assertSame(LoginLog::METHOD_PASSWORD, $log->method);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('client', $log->client);
        $this->assertSame('123456789', $log->device_id);
        $this->assertSame('windows', $log->platform);
        $this->assertSame('RustDesk/1.4', $log->user_agent);
        $this->assertNotNull($log->auth_token_id);
    }

    public function test_client_wrong_password_and_unknown_user_record_the_same_reason(): void
    {
        $user = User::create(['username' => 'alice', 'password' => self::PASSWORD, 'status' => User::STATUS_NORMAL]);

        $this->clientLogin(['username' => 'alice', 'password' => 'Wr0ngPassw0rd!'])
            ->assertOk()->assertJsonPath('error', 'Invalid username or password');
        $this->clientLogin(['username' => 'ghost', 'password' => 'Wr0ngPassw0rd!'])
            ->assertOk()->assertJsonPath('error', 'Invalid username or password');

        $rows = LoginLog::orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['invalid_credentials', 'invalid_credentials'], $rows->pluck('failure_reason')->all());
        $this->assertSame($user->id, $rows[0]->user_id);
        $this->assertNull($rows[1]->user_id);
        $this->assertSame('ghost', $rows[1]->username);
        $this->assertNoPasswordStored('Wr0ngPassw0rd!');
    }

    public function test_client_disabled_account_is_recorded(): void
    {
        User::create(['username' => 'alice', 'password' => self::PASSWORD, 'status' => User::STATUS_DISABLED]);

        $this->clientLogin(['username' => 'alice', 'password' => self::PASSWORD])
            ->assertJsonPath('error', 'Account disabled');

        $this->assertSame('account_disabled', $this->onlyLog()->failure_reason);
    }

    public function test_client_one_request_totp_records_failure_and_success(): void
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        User::create([
            'username' => 'alice', 'password' => self::PASSWORD, 'status' => User::STATUS_NORMAL,
            'two_factor_enabled' => true, 'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(), 'login_verify' => User::LOGIN_VERIFY_TOTP,
        ]);

        $this->clientLogin(['username' => 'alice', 'password' => self::PASSWORD, 'tfaCode' => '000000'])
            ->assertJsonPath('error', 'Wrong 2FA code');
        $this->clientLogin(['username' => 'alice', 'password' => self::PASSWORD, 'tfaCode' => $twoFactor->currentCode($secret)])
            ->assertJsonStructure(['access_token']);

        $rows = LoginLog::orderBy('id')->get();
        $this->assertSame([LoginLog::STATUS_FAILURE, LoginLog::STATUS_SUCCESS], $rows->pluck('status')->all());
        $this->assertSame([LoginLog::METHOD_TOTP, LoginLog::METHOD_TOTP], $rows->pluck('method')->all());
        $this->assertSame('invalid_code', $rows[0]->failure_reason);
    }

    public function test_client_bad_second_step_code_is_recorded(): void
    {
        User::create([
            'username' => 'alice', 'password' => self::PASSWORD, 'status' => User::STATUS_NORMAL,
            'email' => 'alice@example.com', 'login_verify' => User::LOGIN_VERIFY_EMAIL,
        ]);

        $this->clientLogin(['username' => 'alice', 'type' => 'email_code', 'verificationCode' => '000000', 'secret' => 'nope'])
            ->assertJsonPath('error', 'Wrong or expired verification code');

        $log = $this->onlyLog();
        $this->assertSame(LoginLog::METHOD_EMAIL_CODE, $log->method);
        $this->assertSame('invalid_code', $log->failure_reason);
    }

    // --- The console page ------------------------------------------------------------------

    public function test_sign_in_history_shows_and_filters_failures(): void
    {
        $admin = $this->admin();
        LoginLog::create([
            'type' => 'account', 'status' => 'failure', 'method' => 'password', 'username' => 'mallory<script>',
            'failure_reason' => 'invalid_credentials', 'client' => 'webadmin', 'ip' => '203.0.113.9',
        ]);
        LoginLog::create([
            'user_id' => $admin->id, 'type' => 'account', 'status' => 'success', 'method' => 'password',
            'username' => 'admin', 'client' => 'webadmin', 'ip' => '203.0.113.10',
        ]);

        $this->actingAs($admin)->get(route('admin.audit.logins', ['status' => 'failure']))
            ->assertOk()
            ->assertSee('invalid_credentials')
            ->assertSee('mallory&lt;script&gt;', false)
            ->assertDontSee('203.0.113.10');

        $csv = $this->actingAs($admin)->get(route('admin.audit.logins.export'))->streamedContent();
        $this->assertStringContainsString('attempted_name', $csv);
        $this->assertStringContainsString('invalid_credentials', $csv);
    }
}
