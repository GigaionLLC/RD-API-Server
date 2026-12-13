<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemSettings;
use App\Support\EnvironmentSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The tabbed settings screen: environment-backed values are shown read-only with their source,
 * the SMTP password is encrypted at rest and never displayed, and stored SMTP details fill
 * only the gaps the environment leaves.
 */
class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, string>  $vars
     */
    private function environment(array $vars): void
    {
        $this->app->instance(EnvironmentSource::class, new class($vars) extends EnvironmentSource
        {
            /** @param array<string, string> $vars */
            public function __construct(private array $vars) {}

            public function value(string $name): ?string
            {
                $value = trim($this->vars[$name] ?? '');

                return $value === '' ? null : $value;
            }
        });
    }

    private function admin(): User
    {
        return User::create([
            'username' => 'admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    public function test_tabs_and_environment_sources_are_shown(): void
    {
        $this->environment(['RUSTDESK_ID_SERVER' => 'id.example.com']);
        config(['rustdesk.id_server' => 'id.example.com', 'rustdesk.key' => '']);

        $this->actingAs($this->admin())->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('role="tablist"', false)
            ->assertSeeInOrder(['General', 'E-mail', 'Security', 'Data retention', 'Advanced'])
            ->assertSee('id.example.com')
            ->assertSee('Set by environment (RUSTDESK_ID_SERVER)')
            ->assertSee('Default (RUSTDESK_RELAY_SERVER)')
            ->assertSee('Not set')
            ->assertSee('data-rd-savebar', false);
    }

    public function test_a_value_differing_from_the_default_without_a_visible_variable_is_marked_configured(): void
    {
        // Under a cached config the environment is not readable, but the value still came
        // from somewhere other than the built-in default.
        $this->environment([]);
        config(['rustdesk.relay_server' => 'relay.example.com']);

        $this->actingAs($this->admin())->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('Configured (RUSTDESK_RELAY_SERVER)');
    }

    public function test_smtp_password_is_encrypted_at_rest_and_never_displayed(): void
    {
        $this->environment([]);
        $admin = $this->admin();

        $this->actingAs($admin)->putJson(route('admin.settings.smtp'), [
            'host' => 'smtp.example.com',
            'port' => 587,
            'password' => 'Sup3r-Secret-Pw',
            'from' => 'noreply@example.com',
            'encryption' => 'tls',
        ])->assertOk();

        $stored = (string) SystemSetting::where('key', 'smtp.password')->value('value');
        $this->assertNotSame('Sup3r-Secret-Pw', $stored);
        $this->assertSame('Sup3r-Secret-Pw', Crypt::decryptString($stored));
        $this->assertSame('Sup3r-Secret-Pw', app(SystemSettings::class)->secret('smtp.password'));

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('smtp.example.com')
            ->assertSee('saved, not shown')
            ->assertDontSee('Sup3r-Secret-Pw')
            ->assertDontSee($stored, false);

        // Blank keeps the saved password; the explicit checkbox removes it.
        $this->actingAs($admin)->putJson(route('admin.settings.smtp'), ['host' => 'smtp.example.com', 'password' => ''])->assertOk();
        $this->assertSame('Sup3r-Secret-Pw', app(SystemSettings::class)->secret('smtp.password'));

        $this->actingAs($admin)->putJson(route('admin.settings.smtp'), ['host' => 'smtp.example.com', 'clear_password' => true])->assertOk();
        $this->assertSame('', app(SystemSettings::class)->secret('smtp.password'));
    }

    public function test_environment_pinned_smtp_fields_are_read_only_and_cannot_be_shadowed(): void
    {
        $this->environment(['MAIL_HOST' => 'env-smtp.example.com', 'MAIL_PASSWORD' => 'env-password-value']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('env-smtp.example.com')
            ->assertSee('Set by environment (MAIL_HOST)')
            ->assertSee('Set by environment (MAIL_PASSWORD)')
            ->assertDontSee('env-password-value');

        $this->actingAs($admin)->putJson(route('admin.settings.smtp'), [
            'host' => 'shadow.example.com',
            'password' => 'shadow-password',
            'username' => 'console-user',
        ])->assertOk();

        $this->assertNull(SystemSetting::where('key', 'smtp.host')->value('value'));
        $this->assertNull(SystemSetting::where('key', 'smtp.password')->value('value'));
        $this->assertSame('console-user', SystemSetting::where('key', 'smtp.username')->value('value'));
    }

    public function test_stored_smtp_details_fill_only_the_gaps_the_environment_leaves(): void
    {
        $this->environment(['MAIL_PORT' => '2525']);
        $settings = app(SystemSettings::class);
        $settings->put('smtp.host', 'stored.example.com');
        $settings->put('smtp.port', '465');
        $settings->put('smtp.username', 'stored-user');
        $settings->put('smtp.password', 'stored-password');
        $settings->put('smtp.from', 'stored@example.com');
        $settings->put('smtp.encryption', 'ssl');

        config(['mail.default' => 'log', 'mail.mailers.smtp.port' => 2525]);
        $settings->applyMailOverrides();

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('stored.example.com', config('mail.mailers.smtp.host'));
        $this->assertSame(2525, config('mail.mailers.smtp.port'));
        $this->assertSame('stored-user', config('mail.mailers.smtp.username'));
        $this->assertSame('stored-password', config('mail.mailers.smtp.password'));
        $this->assertSame('stored@example.com', config('mail.from.address'));
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
    }

    public function test_an_explicit_non_smtp_mailer_is_left_alone(): void
    {
        $this->environment(['MAIL_MAILER' => 'array']);
        app(SystemSettings::class)->put('smtp.host', 'stored.example.com');

        config(['mail.default' => 'array']);
        app(SystemSettings::class)->applyMailOverrides();

        $this->assertSame('array', config('mail.default'));
    }

    public function test_stored_smtp_is_applied_when_the_mail_manager_is_built(): void
    {
        $this->environment(['MAIL_MAILER' => 'smtp']);
        app(SystemSettings::class)->put('smtp.host', 'resolved.example.com');
        $this->app->forgetInstance('mail.manager');

        $this->app->make('mail.manager');

        $this->assertSame('resolved.example.com', config('mail.mailers.smtp.host'));
    }

    public function test_the_password_migration_encrypts_once_and_reverses(): void
    {
        $migration = require database_path('migrations/2026_12_13_100050_encrypt_smtp_password_setting.php');
        DB::table('system_settings')->insert([
            ['key' => 'smtp.password', 'value' => 'legacy-plaintext', 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'smtp.host', 'value' => 'legacy.example.com', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $migration->up();
        $encrypted = (string) DB::table('system_settings')->where('key', 'smtp.password')->value('value');
        $this->assertNotSame('legacy-plaintext', $encrypted);
        $this->assertSame('legacy-plaintext', Crypt::decryptString($encrypted));

        $migration->up();
        $this->assertSame($encrypted, DB::table('system_settings')->where('key', 'smtp.password')->value('value'));
        $this->assertSame('legacy.example.com', DB::table('system_settings')->where('key', 'smtp.host')->value('value'));

        $migration->down();
        $this->assertSame('legacy-plaintext', DB::table('system_settings')->where('key', 'smtp.password')->value('value'));
    }

    public function test_raw_settings_round_trip_and_never_include_smtp_keys(): void
    {
        $this->environment([]);
        $admin = $this->admin();
        app(SystemSettings::class)->put('smtp.password', 'never-in-grid');

        $this->actingAs($admin)->putJson(route('admin.settings.update'), [
            'setting_keys' => ['custom.flag', 'smtp.host'],
            'setting_values' => ['on', 'hijack.example.com'],
        ])->assertOk();

        $this->assertSame('on', SystemSetting::where('key', 'custom.flag')->value('value'));
        $this->assertNull(SystemSetting::where('key', 'smtp.host')->value('value'));
        $this->assertTrue(app(SystemSettings::class)->hasSecret('smtp.password'));

        $page = $this->actingAs($admin)->get(route('admin.settings.index'))->assertOk();
        $this->assertStringContainsString('custom.flag', (string) $page->getContent());
        $this->assertStringNotContainsString('never-in-grid', (string) $page->getContent());
    }
}
