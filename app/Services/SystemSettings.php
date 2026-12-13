<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Support\EnvironmentSource;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Typed access to the `system_settings` table, and the one place stored settings change how
 * the application behaves.
 *
 * Today that is outbound e-mail. The console's E-mail tab stores SMTP details here; each one
 * applies only when its environment variable is unset, so a value an operator pinned in the
 * environment can never be silently replaced from the console. The SMTP password is stored
 * encrypted with the application key and is never handed back to a browser.
 */
class SystemSettings
{
    public const SMTP_HOST = 'smtp.host';

    public const SMTP_PORT = 'smtp.port';

    public const SMTP_USERNAME = 'smtp.username';

    public const SMTP_PASSWORD = 'smtp.password';

    public const SMTP_FROM = 'smtp.from';

    public const SMTP_ENCRYPTION = 'smtp.encryption';

    /**
     * Stored SMTP keys and the environment variable that takes precedence over each.
     *
     * @var array<string, string>
     */
    public const SMTP_ENV = [
        self::SMTP_HOST => 'MAIL_HOST',
        self::SMTP_PORT => 'MAIL_PORT',
        self::SMTP_USERNAME => 'MAIL_USERNAME',
        self::SMTP_PASSWORD => 'MAIL_PASSWORD',
        self::SMTP_FROM => 'MAIL_FROM_ADDRESS',
        self::SMTP_ENCRYPTION => 'MAIL_SCHEME',
    ];

    /** Keys whose stored value is ciphertext. */
    public const SECRET_KEYS = [self::SMTP_PASSWORD];

    /** Mailers a stored SMTP host may replace: the shipped "nothing configured" default and SMTP itself. */
    private const REPLACEABLE_MAILERS = ['log', 'smtp'];

    public function __construct(private EnvironmentSource $env) {}

    /**
     * @return array<int, string>
     */
    public static function smtpKeys(): array
    {
        return array_keys(self::SMTP_ENV);
    }

    public function get(string $key): string
    {
        $value = SystemSetting::where('key', $key)->orderByDesc('id')->value('value');

        return is_string($value) ? $value : '';
    }

    public function put(string $key, string $value): void
    {
        if (in_array($key, self::SECRET_KEYS, true) && $value !== '') {
            $value = Crypt::encryptString($value);
        }

        SystemSetting::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * The plaintext of a secret setting, for server-side use only. Never render it.
     */
    public function secret(string $key): string
    {
        $stored = $this->get($key);
        if ($stored === '') {
            return '';
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            // Written before encryption at rest, or under a key that has since been rotated
            // away. Never fall back to treating it as plaintext: a value that does not decrypt
            // is unusable, and the console asks for it again.
            return '';
        }
    }

    public function hasSecret(string $key): bool
    {
        return $this->get($key) !== '';
    }

    /**
     * Stored SMTP values for the form, without the password.
     *
     * @return array<string, string>
     */
    public function smtpForm(): array
    {
        $rows = SystemSetting::whereIn('key', self::smtpKeys())->pluck('value', 'key');

        $form = [];
        foreach (self::smtpKeys() as $key) {
            $form[$key] = $key === self::SMTP_PASSWORD ? '' : (string) ($rows[$key] ?? '');
        }

        return $form;
    }

    /**
     * Point Laravel's mailer at the stored SMTP details, field by field, wherever the
     * environment leaves a gap. Runs when the mail manager is first resolved, so it costs
     * nothing on requests that send no mail.
     */
    public function applyMailOverrides(): void
    {
        try {
            $stored = SystemSetting::whereIn('key', self::smtpKeys())->pluck('value', 'key');
        } catch (Throwable $e) {
            // No database yet (first boot, `artisan` before migrating): the environment rules.
            Log::debug('Stored SMTP settings unavailable', ['exception' => $e::class]);

            return;
        }

        $value = fn (string $key): string => trim((string) ($stored[$key] ?? ''));
        $useStored = fn (string $key): bool => ! $this->env->isSet(self::SMTP_ENV[$key]) && $value($key) !== '';

        if (! $useStored(self::SMTP_HOST)) {
            // Without a stored host there is no stored SMTP server to talk to; leave the
            // environment's mailer exactly as it is.
            return;
        }

        $mailer = (string) config('mail.default');
        if (! $this->env->isSet('MAIL_MAILER') || in_array($mailer, self::REPLACEABLE_MAILERS, true)) {
            config(['mail.default' => 'smtp']);
        }

        config(['mail.mailers.smtp.host' => $value(self::SMTP_HOST)]);

        if ($useStored(self::SMTP_PORT)) {
            config(['mail.mailers.smtp.port' => (int) $value(self::SMTP_PORT)]);
        }
        if ($useStored(self::SMTP_USERNAME)) {
            config(['mail.mailers.smtp.username' => $value(self::SMTP_USERNAME)]);
        }
        if ($useStored(self::SMTP_PASSWORD)) {
            $password = $this->secret(self::SMTP_PASSWORD);
            if ($password !== '') {
                config(['mail.mailers.smtp.password' => $password]);
            }
        }
        if ($useStored(self::SMTP_FROM)) {
            config(['mail.from.address' => $value(self::SMTP_FROM)]);
        }
        if ($useStored(self::SMTP_ENCRYPTION)) {
            match ($value(self::SMTP_ENCRYPTION)) {
                'ssl' => config(['mail.mailers.smtp.scheme' => 'smtps']),
                'tls' => config(['mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.require_tls' => true]),
                'none' => config(['mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.auto_tls' => false]),
                default => null,
            };
        }
    }
}
