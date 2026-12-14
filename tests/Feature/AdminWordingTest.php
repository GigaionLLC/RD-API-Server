<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Models\User;
use App\Services\AlarmService;
use App\Services\MailService;
use App\Support\LoginFailureMessage;
use App\Support\RustDeskTerms;
use Database\Seeders\MailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The words the console uses: the sign-in error the login page shows, the glossary that explains
 * RustDesk's vocabulary, and the seeded mail templates.
 *
 * These are the page contents nobody opens in a test by accident, which is exactly why they need
 * one: a login page that starts leaking whether an account exists, or a subject that loses the
 * server's name, is a regression no other test would notice.
 */
class AdminWordingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'admin'.uniqid(),
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    public function test_a_wrong_password_is_told_apart_by_nothing_and_offers_a_next_step(): void
    {
        $user = User::create([
            'username' => 'known-user',
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ]);

        // The controller answers with back(); arriving with a Referer makes that the login page,
        // which is what a browser does. The reason is flashed, the next render shows it.
        $this->from('/admin/login')
            ->post('/admin/login', ['username' => $user->username, 'password' => 'not-the-password'])
            ->assertRedirect('/admin/login');

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('Sign-in failed.')
            ->assertSee('Wrong username or password.')
            ->assertSee('caps lock');
    }

    public function test_the_password_screen_does_not_reveal_that_an_account_exists(): void
    {
        $disabled = User::create([
            'username' => 'switched-off',
            'password' => 'secret12345',
            'status' => User::STATUS_DISABLED,
        ]);

        // The controller can tell this apart from a wrong password; the page must not.
        $this->from('/admin/login')
            ->post('/admin/login', ['username' => $disabled->username, 'password' => 'secret12345'])
            ->assertRedirect('/admin/login');

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('Wrong username or password.')
            // The page's passkey script legitimately toggles a "disabled" attribute, so the
            // assertion is on the refusal wording rather than the bare word.
            ->assertDontSee('Account disabled')
            ->assertDontSee('This account is disabled.')
            ->assertDontSee('not an administrator');
    }

    public function test_an_empty_field_keeps_the_frameworks_message_next_to_the_field(): void
    {
        // "The password field is required." says nothing about any account, so it is shown where
        // the fix is. It must not be replaced by the generic failure wording.
        $this->from('/admin/login')
            ->post('/admin/login', ['username' => 'someone', 'password' => ''])
            ->assertRedirect('/admin/login');

        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('The password field is required.')
            ->assertDontSee('Wrong username or password.');
    }

    public function test_a_rate_limit_repeats_the_wait_and_says_what_to_do(): void
    {
        $described = LoginFailureMessage::describe('Too many login attempts. Try again in 42 seconds.');

        $this->assertSame('Too many attempts.', $described['title']);
        $this->assertStringContainsString('42 seconds', $described['detail']);
        $this->assertStringContainsString('sign-in log', $described['next']);

        $this->assertSame('Sign-in failed.', LoginFailureMessage::describe(null)['title']);
        $this->assertSame('Wrong username or password.', LoginFailureMessage::describe('')['detail']);
    }

    public function test_an_sso_failure_keeps_its_reason_and_points_at_the_server_log(): void
    {
        $described = LoginFailureMessage::describe('SSO sign-in could not be completed. The provider exchange failed; see the server log for the reason.');

        $this->assertSame('Sign-in failed.', $described['title']);
        $this->assertStringContainsString('provider exchange failed', $described['detail']);
        $this->assertStringContainsString('server log', $described['next']);
    }

    public function test_the_login_page_never_renders_the_providers_own_error_text(): void
    {
        // A provider that fails the exchange hands the controller an error string. Whatever it
        // says — an internal hostname, a client id, a stack of JSON — must not reach the page.
        $raw = 'invalid_client: https://idp.corp.internal/oauth token endpoint said no';

        $this->post('/admin/login', ['username' => 'anyone', 'password' => 'secret12345']);
        $this->get(route('admin.login'))->assertOk()->assertDontSee('idp.corp.internal');

        $described = LoginFailureMessage::describe($raw);
        $this->assertStringNotContainsString('idp.corp.internal', $described['detail']);
        $this->assertSame('Wrong username or password.', $described['detail']);
    }

    public function test_every_rustdesk_term_is_explained_in_one_sentence(): void
    {
        $terms = RustDeskTerms::all();

        foreach (['ID server', 'Relay server', 'Public key', 'API server', 'Device policy', 'Address book'] as $term) {
            $this->assertArrayHasKey($term, $terms);
            $this->assertStringEndsWith('.', $terms[$term]);
            $this->assertStringNotContainsString('  ', $terms[$term]);
        }

        // The one place the RustDesk term itself is allowed: it explains the rename.
        $this->assertStringContainsString('strategy', $terms['Device policy']);
        $this->assertSame('', RustDeskTerms::explanation('Not a term'));
    }

    public function test_the_glossary_is_rendered_where_the_terms_are_used(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.setup'))
            ->assertOk()
            ->assertSee('What these words mean')
            ->assertSee(RustDeskTerms::explanation('ID server'));

        $this->actingAs($admin)
            ->get(route('admin.client-config.index'))
            ->assertOk()
            ->assertSee('What these words mean')
            ->assertSee(RustDeskTerms::explanation('Device policy'));
    }

    public function test_seeded_mail_subjects_carry_the_server_name(): void
    {
        $this->seed(MailTemplateSeeder::class);
        $this->seed(MailTemplateSeeder::class); // idempotent: no duplicate rows

        $this->assertSame(4, MailTemplate::query()->count());

        foreach ([
            MailService::TYPE_LOGIN_VERIFY,
            MailService::TYPE_INVITATION,
            MailService::TYPE_ALARM,
            MailService::TYPE_PASSWORD_RESET,
        ] as $type) {
            $subject = (string) MailTemplate::query()->where('type', $type)->value('subject');
            $this->assertStringContainsString('{$app}', $subject, "template {$type} names no server");
        }

        $this->assertStringContainsString('{$inviter}', (string) MailTemplate::query()
            ->where('type', MailService::TYPE_INVITATION)->value('contents'));
        $this->assertStringContainsString('{$ip}', (string) MailTemplate::query()
            ->where('type', MailService::TYPE_PASSWORD_RESET)->value('contents'));
    }

    public function test_a_sent_subject_fills_the_server_name_and_stays_one_line(): void
    {
        Mail::fake();
        $template = MailTemplate::create([
            'type' => MailService::TYPE_INVITATION,
            'name' => 'Invitation',
            'subject' => '{$app}: {$inviter} invited you',
            'contents' => '<p>{$inviter} invited you to {$app}.</p>',
        ]);

        $sent = app(MailService::class)->send(
            null,
            $template->id,
            'invitee@example.test',
            'mail-uuid',
            // A display name with a CRLF in it is the classic header-injection attempt.
            ['inviter' => "Ops\r\nBcc: victim@example.test"],
        );

        $this->assertTrue($sent);
        $log = MailLog::query()->firstOrFail();
        $this->assertStringContainsString((string) config('app.name'), (string) $log->subject);
        // Newlines in a substituted value are the injection: without them the rest of the value
        // is just text on the one header line the subject is.
        $this->assertStringNotContainsString("\r", (string) $log->subject);
        $this->assertStringNotContainsString("\n", (string) $log->subject);
        $this->assertStringEndsWith('invited you', (string) $log->subject);
        // The body keeps the newline out of reach too: it is escaped, not a header.
        $this->assertStringContainsString('invited you to '.config('app.name'), (string) $log->contents);
    }

    public function test_the_alarm_mail_says_where_the_request_came_from(): void
    {
        Mail::fake();
        $this->seed(MailTemplateSeeder::class);

        $user = User::create([
            'username' => 'alarmed',
            'email' => 'alarmed@example.test',
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
            'email_alarm_notification' => true,
        ]);
        $device = Device::create([
            'rustdesk_id' => '123456789',
            'uuid' => 'uuid-alarm',
            'hostname' => 'workshop-pc',
            'user_id' => $user->id,
        ]);

        app(AlarmService::class)->raise($device, '123456789', 'ip_whitelist', 'Connection from an unknown address', '203.0.113.9');

        $log = MailLog::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertStringContainsString('203.0.113.9', (string) $log->contents);
        $this->assertStringNotContainsString('{$ip}', (string) $log->contents);
        $this->assertStringContainsString('workshop-pc', (string) $log->subject);
        $this->assertStringContainsString((string) config('app.name'), (string) $log->subject);
    }

    public function test_an_alarm_without_an_address_still_reads_as_a_sentence(): void
    {
        Mail::fake();
        $this->seed(MailTemplateSeeder::class);

        $user = User::create([
            'username' => 'alarmed-2',
            'email' => 'alarmed-2@example.test',
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
            'email_alarm_notification' => true,
        ]);
        $device = Device::create([
            'rustdesk_id' => '987654321',
            'uuid' => 'uuid-alarm-2',
            'hostname' => 'lobby-pc',
            'user_id' => $user->id,
        ]);

        app(AlarmService::class)->raise($device, '987654321', 'ip_whitelist', 'Connection from an unknown address', null);

        $contents = (string) MailLog::query()->where('user_id', $user->id)->value('contents');
        $this->assertStringContainsString('an unknown address', $contents);
        $this->assertStringNotContainsString('{$ip}', $contents);
    }
}
