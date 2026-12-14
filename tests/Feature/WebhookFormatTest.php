<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Webhook;
use App\Services\WebhookDnsResolver;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Discord and ntfy delivery formats: payload shapes, headers, auto-detection from the URL host,
 * and the administrative path that persists the resolved type.
 */
class WebhookFormatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Delivery must never depend on real DNS in tests; the guard's own behaviour is covered
        // by WebhookDestinationSecurityTest.
        $this->mock(WebhookDnsResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->andReturn(['8.8.8.8']);
        });
    }

    private function hook(string $type, string $url, ?string $secret = null): Webhook
    {
        return Webhook::create([
            'name' => $type.' hook',
            'type' => $type,
            'url' => $url,
            'secret' => $secret,
            'events' => ['alarm.raised'],
            'enabled' => true,
        ]);
    }

    public function test_detect_type_recognises_supported_hosts(): void
    {
        $cases = [
            'https://discord.com/api/webhooks/123/token' => Webhook::TYPE_DISCORD,
            'https://discordapp.com/api/webhooks/123/token' => Webhook::TYPE_DISCORD,
            'https://ptb.discord.com/api/webhooks/123/token' => Webhook::TYPE_DISCORD,
            'https://canary.discord.com/api/webhooks/123/token' => Webhook::TYPE_DISCORD,
            'https://ntfy.sh/my-topic' => Webhook::TYPE_NTFY,
            'https://ntfy.example.com/ops-alerts' => Webhook::TYPE_NTFY,
            'https://push.ntfy.internal/alerts' => Webhook::TYPE_NTFY,
            'https://hooks.slack.com/services/T000/B000/XXXX' => Webhook::TYPE_SLACK,
            'https://api.telegram.org/bot123:abc/sendMessage' => Webhook::TYPE_TELEGRAM,
            'https://example.com/hook' => Webhook::TYPE_GENERIC,
            // A host label that merely starts with "ntfy" is not the product.
            'https://notfynet.example.com/hook' => Webhook::TYPE_GENERIC,
        ];

        foreach ($cases as $url => $expected) {
            $this->assertSame($expected, Webhook::detectType($url), $url);
        }
    }

    public function test_discord_payload_is_content_only_and_cannot_ping_a_server(): void
    {
        Http::fake(['*' => Http::response('', 204)]);

        $hook = $this->hook(Webhook::TYPE_DISCORD, 'https://discord.com/api/webhooks/1/tok');

        app(WebhookService::class)->deliver($hook, 'alarm.raised', [
            'peer_id' => '123456789',
            'message' => 'Login from @everyone',
        ]);

        Http::assertSent(function (ClientRequest $request): bool {
            $body = json_decode($request->body(), true);

            return $request->url() === 'https://discord.com/api/webhooks/1/tok'
                && $request->method() === 'POST'
                && is_array($body)
                && str_contains((string) $body['content'], 'Login from @everyone')
                && $body['allowed_mentions'] === ['parse' => []]
                && ! array_key_exists('text', $body);
        });
    }

    public function test_ntfy_posts_a_plain_text_body_with_title_and_priority_headers(): void
    {
        Http::fake(['*' => Http::response('{"id":"x"}', 200)]);

        $hook = $this->hook(Webhook::TYPE_NTFY, 'https://ntfy.sh/ops');

        app(WebhookService::class)->deliver($hook, 'alarm.raised', [
            'peer_id' => '123456789',
            'message' => 'Unexpected login',
        ]);

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->url() === 'https://ntfy.sh/ops'
                && $request->hasHeader('Title', 'RustDesk alarm')
                && $request->hasHeader('Priority', '4')
                && $request->hasHeader('Tags', 'warning')
                && ! $request->hasHeader('Authorization')
                && str_contains($request->body(), 'Unexpected login');
        });
    }

    public function test_ntfy_sends_the_secret_as_a_bearer_token(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $hook = $this->hook(Webhook::TYPE_NTFY, 'https://ntfy.example.com/ops', 'tk_secret');

        app(WebhookService::class)->deliver($hook, 'connection.new', ['peer_id' => '1']);

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->hasHeader('Authorization', 'Bearer tk_secret')
                && $request->hasHeader('Title', 'RustDesk session started')
                && $request->hasHeader('Priority', '3');
        });
    }

    public function test_auto_type_is_resolved_from_the_url_before_saving(): void
    {
        $admin = User::create([
            'username' => 'admin'.uniqid(), 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);

        $this->actingAs($admin)->post('/admin/webhooks', [
            'name' => 'Ops discord',
            'type' => Webhook::TYPE_AUTO,
            'url' => 'https://discord.com/api/webhooks/42/token',
            'events' => ['alarm.raised'],
            'enabled' => '1',
        ])->assertRedirect();

        $this->assertSame(
            Webhook::TYPE_DISCORD,
            Webhook::where('name', 'Ops discord')->value('type'),
        );
    }

    public function test_an_explicit_type_overrides_detection(): void
    {
        $admin = User::create([
            'username' => 'admin'.uniqid(), 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);

        // A Discord-compatible relay that wants the generic envelope, not Discord's shape.
        $this->actingAs($admin)->post('/admin/webhooks', [
            'name' => 'Relay',
            'type' => Webhook::TYPE_GENERIC,
            'url' => 'https://discord.com/api/webhooks/42/token',
            'events' => ['alarm.raised'],
            'enabled' => '1',
        ])->assertRedirect();

        $this->assertSame(
            Webhook::TYPE_GENERIC,
            Webhook::where('name', 'Relay')->value('type'),
        );
    }

    public function test_redacted_urls_hide_discord_tokens_and_ntfy_topics(): void
    {
        $discord = Webhook::detectType('https://discord.com/api/webhooks/1/secret-token');
        $this->assertSame('discord', $discord);

        $this->assertSame(
            'https://discord.com/api/webhooks/[redacted]',
            $this->hook(Webhook::TYPE_DISCORD, 'https://discord.com/api/webhooks/1/secret-token')->redactedUrl(),
        );
        $this->assertSame(
            'https://ntfy.sh/[redacted]',
            $this->hook(Webhook::TYPE_NTFY, 'https://ntfy.sh/private-topic')->redactedUrl(),
        );
    }
}
