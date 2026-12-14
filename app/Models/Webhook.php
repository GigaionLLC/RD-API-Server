<?php

namespace App\Models;

use App\Support\WebhookUrlRedactor;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An outbound webhook / notification target. Subscribes to one or more server events and
 * delivers them to a Slack incoming webhook, a Telegram bot, or a generic JSON endpoint.
 *
 * @property array<int, string> $events
 * @property Carbon|null $last_triggered_at
 */
#[Fillable([
    'name', 'type', 'url', 'secret', 'events', 'enabled',
    'last_triggered_at', 'last_status', 'failure_count',
])]
#[Hidden(['url', 'secret'])]
class Webhook extends Model
{
    use HasFactory;

    public const TYPE_GENERIC = 'generic';

    public const TYPE_SLACK = 'slack';

    public const TYPE_TELEGRAM = 'telegram';

    public const TYPE_DISCORD = 'discord';

    public const TYPE_NTFY = 'ntfy';

    /**
     * A form-only choice: resolve the concrete type from the destination host before saving.
     * Never persisted — `type` always holds a real delivery format.
     */
    public const TYPE_AUTO = 'auto';

    /**
     * Delivery types, with human labels for the admin UI.
     *
     * @var array<string, string>
     */
    public const TYPES = [
        self::TYPE_GENERIC => 'Generic JSON (POST)',
        self::TYPE_SLACK => 'Slack incoming webhook',
        self::TYPE_TELEGRAM => 'Telegram bot',
        self::TYPE_DISCORD => 'Discord webhook',
        self::TYPE_NTFY => 'ntfy topic',
    ];

    /**
     * The type choices offered when creating a webhook: auto-detection first because it is
     * what almost everyone wants, then the explicit formats for a self-hosted or unusual
     * destination.
     *
     * @var array<string, string>
     */
    public const TYPE_CHOICES = [
        self::TYPE_AUTO => 'Detect from URL',
        self::TYPE_GENERIC => 'Generic JSON (POST)',
        self::TYPE_SLACK => 'Slack incoming webhook',
        self::TYPE_TELEGRAM => 'Telegram bot',
        self::TYPE_DISCORD => 'Discord webhook',
        self::TYPE_NTFY => 'ntfy topic',
    ];

    /**
     * The events a webhook may subscribe to, with human labels for the admin UI.
     *
     * @var array<string, string>
     */
    public const EVENTS = [
        'alarm.raised' => 'Security / operational alarm raised',
        'connection.new' => 'Remote session started',
        'connection.closed' => 'Remote session ended',
        'device.new' => 'New device registered',
        // A reinstall keeps the RustDesk id and changes the uuid; this fires when the change was
        // accepted (App\Services\DeviceIdentity).
        'device.rebound' => 'Device identity re-bound',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'enabled' => 'boolean',
            'last_triggered_at' => 'datetime',
            'failure_count' => 'integer',
            // Encrypted at rest with APP_KEY (migration 2026_12_13_210002); readers see plaintext.
            'secret' => 'encrypted',
        ];
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * Whether this webhook is subscribed to the given event key.
     */
    public function subscribesTo(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }

    /**
     * Guess the delivery format from the destination URL, because the host is the only thing
     * an operator has to know: pasting a Discord or ntfy URL should not require picking a
     * format from a list first. Anything unrecognised stays generic, which accepts any HTTP
     * endpoint, so a miss degrades to "you get the JSON envelope" rather than "delivery fails".
     *
     * Only the host is used (plus the path Slack and Telegram need to discriminate), never the
     * query, so a signed URL cannot masquerade as another provider.
     */
    public static function detectType(string $url): string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! isset($parts['host'])) {
            return self::TYPE_GENERIC;
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        $path = strtolower((string) ($parts['path'] ?? ''));

        if ($host === 'discord.com'
            || $host === 'discordapp.com'
            || str_ends_with($host, '.discord.com')
            || str_ends_with($host, '.discordapp.com')) {
            return self::TYPE_DISCORD;
        }

        // ntfy is self-hostable, so the product name appears as a host label rather than a
        // fixed domain: ntfy.sh, ntfy.example.com, push.ntfy.internal.
        if (in_array('ntfy', explode('.', $host), true)) {
            return self::TYPE_NTFY;
        }

        if (($host === 'hooks.slack.com' || str_ends_with($host, '.slack.com'))
            && str_starts_with($path, '/services/')) {
            return self::TYPE_SLACK;
        }

        if ($host === 'api.telegram.org' && str_starts_with($path, '/bot')) {
            return self::TYPE_TELEGRAM;
        }

        return self::TYPE_GENERIC;
    }

    /**
     * A display-safe destination label. Delivery code must continue using the raw `url` value.
     */
    public function redactedUrl(): string
    {
        return WebhookUrlRedactor::redact((string) $this->url, (string) $this->type);
    }

    /**
     * Remove this webhook's URL and shared secret from a transport or historical error.
     */
    public function redactSensitiveText(string $text): string
    {
        return WebhookUrlRedactor::redactText(
            $text,
            (string) $this->url,
            $this->secret === null ? null : (string) $this->secret,
            (string) $this->type,
        );
    }
}
