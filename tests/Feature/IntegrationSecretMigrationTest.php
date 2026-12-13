<?php

namespace Tests\Feature;

use App\Models\OauthProvider;
use App\Models\Webhook;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The upgrade encrypts existing plaintext OAuth client secrets and webhook secrets in place,
 * skips values that are already encrypted, and decrypts them again on rollback.
 */
class IntegrationSecretMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_existing_secrets_are_encrypted_idempotently_and_roll_back(): void
    {
        $migration = require database_path('migrations/2026_12_13_210002_encrypt_oauth_and_webhook_secrets.php');
        $migration->down();

        $providerId = DB::table('oauth_providers')->insertGetId([
            'op' => 'legacy', 'type' => 'oidc', 'client_id' => 'cid', 'client_secret' => 'legacy-client-secret',
            'scopes' => 'openid', 'issuer' => 'https://idp.example.com', 'auto_register' => false,
            'pkce_enable' => false, 'pkce_method' => 'S256', 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $hookId = DB::table('webhooks')->insertGetId([
            'name' => 'legacy', 'type' => 'generic', 'url' => 'https://example.test/h', 'secret' => 'legacy-hmac',
            'events' => '["alarm.raised"]', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $noSecretId = DB::table('webhooks')->insertGetId([
            'name' => 'plain', 'type' => 'generic', 'url' => 'https://example.test/p', 'secret' => null,
            'events' => '["alarm.raised"]', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration->up();
        $cipher = (string) DB::table('oauth_providers')->where('id', $providerId)->value('client_secret');
        $this->assertSame('legacy-client-secret', Crypt::decryptString($cipher));
        $this->assertSame('legacy-client-secret', OauthProvider::findOrFail($providerId)->client_secret);
        $this->assertSame('legacy-hmac', Webhook::findOrFail($hookId)->secret);
        $this->assertNull(DB::table('webhooks')->where('id', $noSecretId)->value('secret'));

        // A second run leaves already-encrypted values untouched (no double encryption).
        $migration->up();
        $this->assertSame($cipher, DB::table('oauth_providers')->where('id', $providerId)->value('client_secret'));
        $this->assertSame('legacy-hmac', Webhook::findOrFail($hookId)->secret);

        $migration->down();
        $this->assertSame('legacy-client-secret', DB::table('oauth_providers')->where('id', $providerId)->value('client_secret'));
        $this->assertSame('legacy-hmac', DB::table('webhooks')->where('id', $hookId)->value('secret'));

        $migration->up();
    }
}
