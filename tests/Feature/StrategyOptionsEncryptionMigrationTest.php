<?php

namespace Tests\Feature;

use App\Models\Strategy;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `strategies.options` is encrypted at rest: a strategy can carry credentials (proxy-password,
 * default-connect-password, TURN credentials in ice-servers). The migration encrypts existing
 * rows idempotently and rolls back to the plaintext JSON column.
 */
class StrategyOptionsEncryptionMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'migrations/2026_12_13_300002_encrypt_strategy_options.php';

    public function test_existing_options_are_encrypted_idempotently_and_roll_back(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();

        $plain = '{"proxy-password":"legacy-secret","enable-audio":"N"}';
        $id = DB::table('strategies')->insertGetId([
            'name' => 'Legacy', 'enabled' => true, 'options' => $plain, 'modified_at' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration->up();
        $first = (string) DB::table('strategies')->where('id', $id)->value('options');
        $this->assertStringNotContainsString('legacy-secret', $first);
        $this->assertSame($plain, Crypt::decryptString($first));
        $this->assertSame(['proxy-password' => 'legacy-secret', 'enable-audio' => 'N'], Strategy::findOrFail($id)->options);

        // Running it again does not double-encrypt.
        $migration->up();
        $this->assertSame($first, DB::table('strategies')->where('id', $id)->value('options'));

        $migration->down();
        $this->assertSame($plain, DB::table('strategies')->where('id', $id)->value('options'));

        $migration->up();
        $this->assertSame('legacy-secret', Strategy::findOrFail($id)->options['proxy-password']);
    }

    public function test_new_strategies_are_stored_encrypted_and_pushed_in_plaintext(): void
    {
        $strategy = Strategy::create([
            'name' => 'Proxy', 'enabled' => true, 'modified_at' => 1,
            'options' => ['proxy-url' => 'http://proxy.example.com:3128', 'proxy-password' => 'p4ss-at-rest'],
        ]);

        $raw = (string) DB::table('strategies')->where('id', $strategy->id)->value('options');
        $this->assertStringNotContainsString('p4ss-at-rest', $raw);
        $this->assertStringNotContainsString('proxy-password', $raw);
        $this->assertSame('p4ss-at-rest', $strategy->fresh()->options['proxy-password']);
        $this->assertSame('p4ss-at-rest', $strategy->fresh()->pushableOptions()['proxy-password']);
    }
}
