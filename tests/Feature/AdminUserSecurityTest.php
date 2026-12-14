<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\AuthToken;
use App\Models\ConsoleAudit;
use App\Models\Group;
use App\Models\LdapIdentity;
use App\Models\User;
use App\Models\UserThird;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The security card on the user edit page: list and end that account's console sessions, revoke its
 * client tokens, reset its two-factor enrollment, and unlink a federated identity.
 *
 * These are all "take away a way in" actions, so the tests care as much about who is refused as
 * about the effects: a delegated user manager must not reach an account outside their groups, a
 * delegated manager must not touch an administrator, the break-glass account keeps its second
 * factor, and an SSO-only account cannot lose its last identity.
 */
class AdminUserSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $protected = false): User
    {
        $admin = User::create([
            'username' => 'admin'.uniqid(),
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);

        if ($protected) {
            $admin->forceFill(['is_protected_admin' => true])->save();
        }

        return $admin;
    }

    private function user(string $name, ?Group $group = null, array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => $name,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
            'group_id' => $group?->id,
        ], $overrides));
    }

    private function sessionRow(User $user, string $id, string $ip = '203.0.113.9'): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => $ip,
            'user_agent' => 'Mozilla/5.0 (console test)',
            // A real payload shape: the framework unserializes base64(serialize([...])).
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
    }

    private function token(User $user, string $rustdeskId, string $plain): AuthToken
    {
        return AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => max(1, (int) $user->credential_version),
            'rustdesk_id' => $rustdeskId,
            'device_name' => 'Laptop '.$rustdeskId,
            'token' => $plain,
            'status' => AuthToken::STATUS_ACTIVE,
            'expires_at' => now()->addDay(),
        ]);
    }

    public function test_the_edit_page_lists_sessions_tokens_and_linked_identities(): void
    {
        $admin = $this->admin();
        $user = $this->user('listed-user');
        config(['session.driver' => 'database']);
        $this->sessionRow($user, str_repeat('a', 40), '198.51.100.7');
        $this->token($user, 'client-77', 'plain-client-token');
        LdapIdentity::create([
            'user_id' => $user->id,
            'provider' => 'corp-directory',
            'subject_hash' => hash('sha256', 'ldap-subject'),
        ]);
        UserThird::create([
            'user_id' => $user->id,
            'open_id' => 'oidc-subject',
            'name' => 'Directory Person',
            'type' => 'oidc',
            'op' => 'keycloak',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.edit', $user))
            ->assertOk()
            ->assertSee('Console sessions')
            ->assertSee('198.51.100.7')
            ->assertSee('client-77')
            ->assertSee('corp-directory')
            ->assertSee('keycloak')
            ->assertSee('Directory Person')
            // The value of a token is never rendered: only its digest is stored.
            ->assertDontSee('plain-client-token');
    }

    public function test_one_console_session_can_be_ended(): void
    {
        $admin = $this->admin();
        $user = $this->user('session-owner');
        config(['session.driver' => 'database']);
        $this->sessionRow($user, str_repeat('b', 40));
        $this->sessionRow($user, str_repeat('c', 40));

        $this->actingAs($admin)
            ->delete(route('admin.users.sessions.destroy', ['user' => $user, 'session' => str_repeat('b', 40)]))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('sessions', ['id' => str_repeat('b', 40)]);
        $this->assertDatabaseHas('sessions', ['id' => str_repeat('c', 40)]);
    }

    public function test_ending_an_already_ended_session_says_so(): void
    {
        $admin = $this->admin();
        $user = $this->user('session-owner');
        config(['session.driver' => 'database']);

        $this->actingAs($admin)
            ->delete(route('admin.users.sessions.destroy', ['user' => $user, 'session' => str_repeat('d', 40)]))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHasErrors('sessions');
    }

    public function test_all_of_another_accounts_sessions_can_be_ended(): void
    {
        $admin = $this->admin();
        $user = $this->user('session-owner');
        config(['session.driver' => 'database']);
        $this->sessionRow($user, str_repeat('e', 40));
        $this->sessionRow($user, str_repeat('f', 40));

        $this->actingAs($admin)
            ->delete(route('admin.users.sessions.destroy-all', $user))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    public function test_ending_all_of_your_own_sessions_keeps_the_one_you_are_using(): void
    {
        $admin = $this->admin();
        config(['session.driver' => 'database']);

        $this->actingAs($admin);
        $current = (string) session()->getId();
        $this->sessionRow($admin, $current);
        $this->sessionRow($admin, str_repeat('g', 40));

        $this->withCookie((string) config('session.cookie'), $current)
            ->delete(route('admin.users.sessions.destroy-all', $admin))
            ->assertRedirect(route('admin.users.edit', $admin).'#security')
            ->assertSessionHas('status');

        $this->assertDatabaseHas('sessions', ['id' => $current]);
        $this->assertDatabaseMissing('sessions', ['id' => str_repeat('g', 40)]);
    }

    public function test_ending_the_session_you_are_using_signs_you_out(): void
    {
        $admin = $this->admin();
        config(['session.driver' => 'database']);

        $this->actingAs($admin);
        $current = (string) session()->getId();
        $this->sessionRow($admin, $current);

        $this->withCookie((string) config('session.cookie'), $current)
            ->delete(route('admin.users.sessions.destroy', ['user' => $admin, 'session' => $current]))
            ->assertRedirect(route('admin.login'));

        $this->assertGuest();
    }

    public function test_session_actions_are_refused_when_sessions_are_not_stored_in_the_database(): void
    {
        $admin = $this->admin();
        $user = $this->user('session-owner');

        $this->actingAs($admin)
            ->delete(route('admin.users.sessions.destroy-all', $user))
            ->assertStatus(409);
    }

    public function test_one_token_can_be_revoked(): void
    {
        $admin = $this->admin();
        $user = $this->user('token-owner');
        $first = $this->token($user, 'device-one', 'token-one');
        $second = $this->token($user, 'device-two', 'token-two');

        $this->actingAs($admin)
            ->delete(route('admin.users.tokens.destroy', ['user' => $user, 'token' => $first->id]))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $this->assertSame(AuthToken::STATUS_REVOKED, $first->refresh()->status);
        $this->assertSame(AuthToken::STATUS_ACTIVE, $second->refresh()->status);
    }

    public function test_all_tokens_can_be_revoked(): void
    {
        $admin = $this->admin();
        $user = $this->user('token-owner');
        $first = $this->token($user, 'device-one', 'token-one');
        $second = $this->token($user, 'device-two', 'token-two');

        $this->actingAs($admin)
            ->delete(route('admin.users.tokens.destroy-all', $user))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $this->assertSame(AuthToken::STATUS_REVOKED, $first->refresh()->status);
        $this->assertSame(AuthToken::STATUS_REVOKED, $second->refresh()->status);
    }

    public function test_a_token_of_another_account_is_not_reachable_through_this_account(): void
    {
        $admin = $this->admin();
        $user = $this->user('token-owner');
        $other = $this->user('other-owner');
        $foreign = $this->token($other, 'device-three', 'token-three');

        $this->actingAs($admin)
            ->delete(route('admin.users.tokens.destroy', ['user' => $user, 'token' => $foreign->id]))
            ->assertNotFound();

        $this->assertSame(AuthToken::STATUS_ACTIVE, $foreign->refresh()->status);
    }

    public function test_resetting_two_factor_clears_the_enrollment(): void
    {
        $admin = $this->admin();
        $user = $this->user('totp-user', null, [
            'two_factor_enabled' => true,
            'two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => ['hashed-code-one'],
            'login_verify' => User::LOGIN_VERIFY_TOTP,
        ]);
        // The replay counter is not mass assignable, so it takes an explicit write.
        $user->forceFill(['two_factor_last_counter' => 42])->save();

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $user))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $user->refresh();
        $this->assertFalse($user->two_factor_enabled);
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_last_counter);
        $this->assertSame(User::LOGIN_VERIFY_OFF, $user->login_verify);
        // The password is a separate credential and must survive a factor reset.
        $this->assertSame(1, $user->credential_version);
    }

    public function test_resetting_two_factor_keeps_email_verification(): void
    {
        $admin = $this->admin();
        $user = $this->user('email-user', null, [
            'email' => 'email-user@example.test',
            'login_verify' => User::LOGIN_VERIFY_EMAIL,
        ]);

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $user))
            ->assertRedirect();

        $this->assertSame(User::LOGIN_VERIFY_EMAIL, $user->refresh()->login_verify);
    }

    public function test_the_break_glass_administrator_keeps_its_second_factor(): void
    {
        $admin = $this->admin();
        $protected = $this->admin(true);
        $protected->forceFill([
            'two_factor_enabled' => true,
            'two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
            'login_verify' => User::LOGIN_VERIFY_TOTP,
        ])->save();

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $protected))
            ->assertRedirect(route('admin.users.edit', $protected).'#security')
            ->assertSessionHasErrors('two_factor');

        $this->assertTrue($protected->refresh()->two_factor_enabled);
        $this->assertSame(User::LOGIN_VERIFY_TOTP, $protected->login_verify);
    }

    public function test_resetting_two_factor_on_an_account_without_one_is_a_no_op(): void
    {
        $admin = $this->admin();
        $user = $this->user('plain-user');

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $user))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $this->assertFalse($user->refresh()->two_factor_enabled);
    }

    public function test_unlinking_one_of_two_identities_keeps_the_other(): void
    {
        $admin = $this->admin();
        $user = $this->user('federated-user');
        $ldap = LdapIdentity::create([
            'user_id' => $user->id,
            'provider' => 'corp-directory',
            'subject_hash' => hash('sha256', 'ldap-subject'),
        ]);
        $sso = UserThird::create([
            'user_id' => $user->id,
            'open_id' => 'oidc-subject',
            'type' => 'oidc',
            'op' => 'keycloak',
        ]);

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->delete(route('admin.users.identities.destroy', [
                'user' => $user, 'kind' => 'ldap', 'identity' => $ldap->id,
            ]))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status');

        $this->assertModelMissing($ldap);
        $this->assertModelExists($sso);
    }

    public function test_unlinking_the_last_identity_warns_that_a_password_is_needed(): void
    {
        $admin = $this->admin();
        $user = $this->user('federated-user');
        $ldap = LdapIdentity::create([
            'user_id' => $user->id,
            'provider' => 'corp-directory',
            'subject_hash' => hash('sha256', 'ldap-subject'),
        ]);

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->delete(route('admin.users.identities.destroy', [
                'user' => $user, 'kind' => 'ldap', 'identity' => $ldap->id,
            ]))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHas('status', fn (string $message): bool => str_contains($message, 'no external identity'));

        $this->assertModelMissing($ldap);
    }

    public function test_an_sso_only_account_refuses_to_lose_its_last_identity(): void
    {
        $admin = $this->admin();
        $user = $this->user('sso-only-user', null, ['force_sso' => true]);
        $sso = UserThird::create([
            'user_id' => $user->id,
            'open_id' => 'oidc-subject',
            'type' => 'oidc',
            'op' => 'keycloak',
        ]);

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->delete(route('admin.users.identities.destroy', [
                'user' => $user, 'kind' => 'sso', 'identity' => $sso->id,
            ]))
            ->assertRedirect(route('admin.users.edit', $user).'#security')
            ->assertSessionHasErrors('identities');

        $this->assertModelExists($sso);
    }

    public function test_a_delegated_user_manager_cannot_manage_a_privileged_account(): void
    {
        $delegate = $this->user('user-manager');
        $delegate->adminRoles()->attach(AdminRole::create([
            'name' => 'User manager',
            'type' => AdminRole::TYPE_GLOBAL,
            'scope' => [],
            'perms' => ['users.view', 'users.edit'],
        ]));
        $target = $this->user('another-admin', null, ['is_admin' => true]);
        $sso = UserThird::create([
            'user_id' => $target->id,
            'open_id' => 'oidc-subject',
            'type' => 'oidc',
            'op' => 'keycloak',
        ]);

        $this->actingAs($delegate)
            ->confirmSensitiveAction()
            ->delete(route('admin.users.identities.destroy', [
                'user' => $target, 'kind' => 'sso', 'identity' => $sso->id,
            ]))
            ->assertForbidden();

        $this->actingAs($delegate)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $target))
            ->assertForbidden();

        $this->assertModelExists($sso);
    }

    public function test_a_group_scoped_user_manager_cannot_reach_an_account_outside_their_groups(): void
    {
        $inside = Group::create(['name' => 'Inside', 'type' => Group::TYPE_DEFAULT]);
        $outside = Group::create(['name' => 'Outside', 'type' => Group::TYPE_DEFAULT]);
        $delegate = $this->user('scoped-manager', $inside);
        $delegate->adminRoles()->attach(AdminRole::create([
            'name' => 'Scoped manager',
            'type' => AdminRole::TYPE_GROUP,
            'scope' => [$inside->id],
            'perms' => ['users.view', 'users.edit'],
        ]));
        $target = $this->user('outside-user', $outside);

        $this->actingAs($delegate)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $target))
            ->assertForbidden();
    }

    public function test_each_action_is_written_to_the_console_audit_log(): void
    {
        $admin = $this->admin();
        $user = $this->user('audited-user');
        $token = $this->token($user, 'device-audit', 'token-audit');

        $this->actingAs($admin)
            ->confirmSensitiveAction()
            ->post(route('admin.users.two-factor.reset', $user))
            ->assertRedirect();
        $this->actingAs($admin)
            ->delete(route('admin.users.tokens.destroy', ['user' => $user, 'token' => $token->id]))
            ->assertRedirect();

        $this->assertSame(1, ConsoleAudit::where('route_name', 'admin.users.two-factor.reset')
            ->where('user_id', $admin->id)->count());
        $this->assertSame(1, ConsoleAudit::where('route_name', 'admin.users.tokens.destroy')
            ->where('user_id', $admin->id)->count());
    }
}
