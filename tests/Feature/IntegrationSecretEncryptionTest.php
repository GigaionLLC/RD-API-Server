<?php

namespace Tests\Feature;

use App\Models\OauthProvider;
use App\Models\User;
use App\Models\UserThird;
use App\Models\Webhook;
use App\Services\OidcDnsResolver;
use App\Services\WebhookDnsResolver;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * OAuth provider client secrets and webhook signing secrets are encrypted with APP_KEY in the
 * database, every reader still sees the plaintext, and admin forms never re-display them.
 */
class IntegrationSecretEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_SECRET = 'oidc-client-secret-value';

    private function admin(): User
    {
        return User::create([
            'username' => 'admin', 'password' => 'secret12345', 'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    private function provider(): OauthProvider
    {
        return OauthProvider::create([
            'op' => 'keycloak', 'type' => 'oidc', 'client_id' => 'rustdesk',
            'client_secret' => self::CLIENT_SECRET, 'scopes' => 'openid,profile,email',
            'issuer' => 'https://kc.example.com/realms/test',
            'auto_register' => false, 'pkce_enable' => false, 'pkce_method' => 'S256', 'enabled' => true,
        ]);
    }

    public function test_client_secret_is_ciphertext_in_the_database(): void
    {
        $provider = $this->provider();

        $raw = (string) DB::table('oauth_providers')->where('id', $provider->id)->value('client_secret');
        $this->assertNotSame(self::CLIENT_SECRET, $raw);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $raw);
        $this->assertSame(self::CLIENT_SECRET, Crypt::decryptString($raw));
        $this->assertSame(self::CLIENT_SECRET, $provider->fresh()->client_secret);
    }

    public function test_oidc_token_exchange_still_sends_the_plaintext_secret(): void
    {
        $this->provider();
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
                'preferred_username' => 'admin', 'email_verified' => true,
            ], 200),
        ]);
        $admin = $this->admin();
        UserThird::create([
            'user_id' => $admin->id, 'op' => 'keycloak', 'open_id' => 'kc-123', 'type' => 'oidc',
            'username' => 'admin', 'email' => 'admin@example.com',
        ]);

        $this->withSession(['admin_sso' => ['state' => 'st4te', 'op' => 'keycloak', 'remember' => false]])
            ->get(route('admin.sso.callback', ['op' => 'keycloak', 'state' => 'st4te', 'code' => 'abc']))
            ->assertRedirect(route('admin.dashboard'));

        Http::assertSent(fn (HttpRequest $req): bool => str_contains($req->url(), '/token')
            && ($req->data()['client_secret'] ?? null) === self::CLIENT_SECRET);
    }

    public function test_provider_edit_form_never_shows_the_secret_and_blank_keeps_it(): void
    {
        $provider = $this->provider();
        $admin = $this->admin();
        $raw = (string) DB::table('oauth_providers')->where('id', $provider->id)->value('client_secret');

        $this->actingAs($admin)->get(route('admin.oauth-providers.edit', $provider))
            ->assertOk()
            ->assertDontSee(self::CLIENT_SECRET)
            ->assertDontSee($raw);

        $this->actingAs($admin)->confirmSensitiveAction()->put(route('admin.oauth-providers.update', $provider), [
            'op' => 'keycloak', 'type' => 'oidc', 'client_id' => 'rustdesk-2', 'client_secret' => '',
            'scopes' => 'openid,profile,email', 'issuer' => 'https://kc.example.com/realms/test',
            'pkce_method' => 'S256', 'enabled' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame('rustdesk-2', $provider->fresh()->client_id);
        $this->assertSame(self::CLIENT_SECRET, $provider->fresh()->client_secret);
    }

    public function test_webhook_secret_is_encrypted_and_still_signs_deliveries(): void
    {
        $this->mock(WebhookDnsResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->andReturn(['8.8.8.8']);
        });
        Http::fake(['*' => Http::response('', 200)]);
        $hook = Webhook::create([
            'name' => 'signed', 'type' => Webhook::TYPE_GENERIC, 'url' => 'https://example.test/s',
            'secret' => 'hmac-topsecret', 'events' => ['alarm.raised'], 'enabled' => true,
        ]);

        $raw = (string) DB::table('webhooks')->where('id', $hook->id)->value('secret');
        $this->assertStringNotContainsString('hmac-topsecret', $raw);
        $this->assertSame('hmac-topsecret', Crypt::decryptString($raw));

        app(WebhookService::class)->deliver($hook->fresh(), 'alarm.raised', ['peer_id' => '9']);

        Http::assertSent(fn (HttpRequest $req): bool => ($req->header('X-RustDesk-Signature')[0] ?? '')
            === 'sha256='.hash_hmac('sha256', $req->body(), 'hmac-topsecret'));
    }

    public function test_webhook_update_keeps_a_blank_secret_and_can_clear_it_explicitly(): void
    {
        $this->mock(WebhookDnsResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->andReturn(['8.8.8.8']);
        });
        $admin = $this->admin();
        $hook = Webhook::create([
            'name' => 'signed', 'type' => Webhook::TYPE_GENERIC, 'url' => 'https://example.test/s',
            'secret' => 'hmac-topsecret', 'events' => ['alarm.raised'], 'enabled' => true,
        ]);
        $form = [
            'name' => 'renamed', 'type' => Webhook::TYPE_GENERIC, 'url' => 'https://example.test/s',
            'secret' => '', 'events' => ['alarm.raised'], 'enabled' => '1',
        ];

        $this->actingAs($admin)->put(route('admin.webhooks.update', $hook), $form)->assertSessionHasNoErrors();
        $this->assertSame('renamed', $hook->fresh()->name);
        $this->assertSame('hmac-topsecret', $hook->fresh()->secret);

        $this->actingAs($admin)->get(route('admin.webhooks.index'))->assertOk()->assertDontSee('hmac-topsecret');

        $this->actingAs($admin)->put(route('admin.webhooks.update', $hook), ['clear_secret' => '1'] + $form);
        $this->assertNull($hook->fresh()->secret);
    }
}
