<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\AuthToken;
use App\Models\DeployToken;
use App\Models\LdapIdentity;
use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * Console password recovery by email.
 *
 * Task requirement: forgot-password for the admin console with a signed, single-use, 30-minute
 * link, one generic answer whatever the address matches, rate limiting, availability only when a
 * real mail transport is configured, and every session signed out after the reset.
 */
class ConsolePasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_is_refused_and_hidden_when_no_mail_transport_is_configured(): void
    {
        // The test environment's own default: the array mailer accepts a message and drops it.
        config(['mail.default' => 'array']);
        $user = $this->operator('mail-off', 'mail-off@example.com');

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertDontSee(route('admin.password.request'), false);

        $this->get(route('admin.password.request'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username');

        $this->from(route('admin.password.request'))
            ->post(route('admin.password.email'), ['email' => 'mail-off@example.com'])
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username')
            ->assertSessionMissing('status');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'mail-off@example.com']);

        // Even a correctly signed link is refused: without a transport we never mailed one.
        $link = URL::temporarySignedRoute('admin.password.reset', now()->addMinutes(30), [
            'account' => $user->id,
            'token' => 'never-mailed',
        ]);
        $this->get($link)
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username');

        $this->post(route('admin.password.update'), [
            'account' => $user->id,
            'token' => 'never-mailed',
            'password' => 'recovered-password-2026',
            'password_confirmation' => 'recovered-password-2026',
        ])->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors('username');

        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
    }

    public function test_the_request_answers_the_same_whatever_the_address_matches(): void
    {
        $this->deliverable();
        $known = $this->operator('known', 'known@example.com');
        $disabled = $this->operator('disabled', 'disabled@example.com');
        $disabled->forceFill(['status' => User::STATUS_DISABLED])->save();
        $linked = $this->operator('linked', 'linked@example.com');
        LdapIdentity::create([
            'user_id' => $linked->id,
            'provider' => 'default',
            'subject_hash' => hash('sha256', 'reset-ldap-subject'),
        ]);

        $answer = $this->requestLink('known@example.com');
        $this->assertStringContainsString('If an account matches that address', $answer);
        $this->assertStringContainsString(PasswordResetService::TTL_MINUTES.' minutes', $answer);
        $this->assertCount(1, $this->delivered());

        // A disabled account, a federated account and an unknown address are all answered with
        // the very same sentence, and none of them is mailed.
        foreach (['disabled@example.com', 'linked@example.com', 'nobody@example.com'] as $address) {
            $this->flushSession();
            $this->assertSame($answer, $this->requestLink($address));
        }
        $this->assertCount(1, $this->delivered());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'disabled@example.com']);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $known->email]);
    }

    public function test_a_mailed_link_lets_the_operator_choose_a_new_password_and_signs_out_every_session(): void
    {
        $this->deliverable();
        config(['session.driver' => 'database']);

        $user = $this->operator('recover', 'recover@example.com');
        $user->forceFill(['remember_token' => 'old-remember-token'])->save();
        $auth = AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => 1,
            'token' => 'recover-auth-token',
            'status' => AuthToken::STATUS_ACTIVE,
        ]);
        [, $apiKey] = $this->apiKey($user);
        $deployToken = DeployToken::create([
            'user_id' => $user->id,
            'credential_version' => 1,
            'token' => 'recover-deploy-token',
            'name' => 'recover-deploy-token',
        ]);
        $this->insertSession('recover-session', (int) $user->id);

        $this->requestLink('recover@example.com');

        $link = $this->mailLink();
        $this->assertStringContainsString('/admin/password/reset/'.$user->id.'/', $link);

        $this->get($link)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('name="token"', false)
            ->assertSee('name="account"', false);

        $token = $this->tokenFrom($link);
        $this->post(route('admin.password.update'), [
            'account' => $user->id,
            'token' => $token,
            'password' => 'recovered-password-2026',
            'password_confirmation' => 'recovered-password-2026',
        ])->assertRedirect(route('admin.login'))
            ->assertSessionHas('status');

        $user->refresh();
        $this->assertTrue(Hash::check('recovered-password-2026', (string) $user->password));
        $this->assertFalse(Hash::check('secret12345', (string) $user->password));
        $this->assertSame(2, (int) $user->credential_version);
        $this->assertNotSame('old-remember-token', $user->remember_token);
        $this->assertSame(AuthToken::STATUS_REVOKED, $auth->refresh()->status);
        $this->assertModelMissing($apiKey);
        $this->assertModelMissing($deployToken);
        $this->assertDatabaseMissing('sessions', ['id' => 'recover-session']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'recover@example.com']);

        // Single use: the same link and token are spent the moment the password is replaced.
        $this->flushSession();
        $this->get($link)
            ->assertRedirect(route('admin.password.request'))
            ->assertSessionHasErrors('email');

        $this->post(route('admin.password.update'), [
            'account' => $user->id,
            'token' => $token,
            'password' => 'second-recovered-password',
            'password_confirmation' => 'second-recovered-password',
        ])->assertRedirect(route('admin.password.request'))
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('recovered-password-2026', (string) $user->fresh()->password));
    }

    public function test_a_tampered_expired_or_unmailed_link_is_refused(): void
    {
        $this->deliverable();
        $user = $this->operator('guarded', 'guarded@example.com');
        $other = $this->operator('guarded-other', 'guarded-other@example.com');

        $this->requestLink('guarded@example.com');
        $link = $this->mailLink();
        $token = $this->tokenFrom($link);

        // Editing the account id breaks the signature, so one operator's link cannot be aimed at
        // another account.
        $tampered = (string) preg_replace('#/reset/\d+/#', '/reset/'.$other->id.'/', $link);
        $this->assertNotSame($link, $tampered);
        $this->get($tampered)
            ->assertRedirect(route('admin.password.request'))
            ->assertSessionHasErrors('email');

        // A valid signature over a token that was never mailed is still not enough: the stored
        // hash is the authority on which links exist.
        $this->get($this->signedLink($user, 'never-mailed-token'))
            ->assertRedirect(route('admin.password.request'))
            ->assertSessionHasErrors('email');

        // The link expires on its own after the advertised window.
        $this->travel(PasswordResetService::TTL_MINUTES + 1)->minutes();
        $this->get($link)
            ->assertRedirect(route('admin.password.request'))
            ->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('secret12345', (string) $user->fresh()->password));
        $this->assertSame(1, (int) $user->fresh()->credential_version);
    }

    public function test_a_weak_password_does_not_spend_the_link(): void
    {
        $this->deliverable();
        $user = $this->operator('weak', 'weak@example.com');

        $this->requestLink('weak@example.com');
        $link = $this->mailLink();
        $token = $this->tokenFrom($link);

        $this->from($link)->post(route('admin.password.update'), [
            'account' => $user->id,
            'token' => $token,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertRedirect($link)
            ->assertSessionHasErrors('password');

        $this->assertSame(1, (int) $user->fresh()->credential_version);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'weak@example.com']);

        $this->post(route('admin.password.update'), [
            'account' => $user->id,
            'token' => $token,
            'password' => 'recovered-password-2026',
            'password_confirmation' => 'recovered-password-2026',
        ])->assertRedirect(route('admin.login'));
        $this->assertTrue(Hash::check('recovered-password-2026', (string) $user->fresh()->password));
    }

    public function test_the_request_is_rate_limited_per_source(): void
    {
        $this->deliverable();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from(route('admin.password.request'))
                ->post(route('admin.password.email'), ['email' => 'rate@example.com'])
                ->assertSessionHasNoErrors();
        }

        $this->from(route('admin.password.request'))
            ->post(route('admin.password.email'), ['email' => 'rate@example.com'])
            ->assertRedirect(route('admin.password.request'))
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString(
            'Too many reset requests',
            (string) session('errors')?->first('email'),
        );
    }

    /**
     * Point the mailer at a transport that records messages instead of delivering them, so the
     * suite can read the link the operator would have received.
     */
    private function deliverable(): void
    {
        config([
            'mail.default' => 'console-reset-test',
            'mail.mailers.console-reset-test' => ['transport' => 'array'],
        ]);
        Mail::purge();
    }

    private function requestLink(string $address): string
    {
        $this->from(route('admin.password.request'))
            ->post(route('admin.password.email'), ['email' => $address])
            ->assertRedirect(route('admin.password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        return (string) session('status');
    }

    /**
     * @return Collection<int, SentMessage>
     */
    private function delivered()
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages();
    }

    private function mailLink(): string
    {
        $messages = $this->delivered();
        $this->assertCount(1, $messages, 'Exactly one reset message was expected.');

        $body = (string) $messages->last()->getOriginalMessage()->getTextBody();
        $this->assertSame(
            1,
            preg_match('#https?://\S+/admin/password/reset/\d+/\S+#', $body, $matches),
            'The message does not carry a reset link.',
        );

        return $matches[0];
    }

    private function signedLink(User $user, string $token): string
    {
        return URL::temporarySignedRoute('admin.password.reset', now()->addMinutes(PasswordResetService::TTL_MINUTES), [
            'account' => $user->id,
            'token' => $token,
        ]);
    }

    private function tokenFrom(string $link): string
    {
        // The token is the last path segment of /admin/password/reset/{account}/{token}; the
        // query string only carries the signature.
        return (string) basename((string) parse_url($link, PHP_URL_PATH));
    }

    private function operator(string $username, string $email): User
    {
        $user = User::create([
            'username' => $username,
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
        $user->forceFill(['email' => $email])->save();

        return $user;
    }

    /**
     * @return array{0: string, 1: ApiKey}
     */
    private function apiKey(User $user): array
    {
        [$plain, $prefix, $hash] = ApiKey::generateSecret();

        return [$plain, ApiKey::create([
            'user_id' => $user->id,
            'credential_version' => 1,
            'name' => 'Recovery key',
            'token_hash' => $hash,
            'prefix' => $prefix,
            'scopes' => ['devices.read'],
        ])];
    }

    private function insertSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => time(),
        ]);
    }
}
