<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Strategy;
use App\Models\User;
use App\Services\StrategyService;
use App\Support\StrategyOptionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A strategy's `options` map can carry credentials: `proxy-password`, `default-connect-password`,
 * TURN credentials inside `ice-servers`, and whatever an administrator pasted as a custom key.
 * The column is therefore encrypted at rest (Strategy::casts), the editor never sends a stored
 * credential back to the browser, and an empty credential field means "keep what is stored"
 * unless the administrator ticks "Clear the stored value".
 */
class StrategySecretOptionsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'TURN-p4ssw0rd-do-not-echo';

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= User::create([
            'username' => 'admin', 'password' => 'secret12345',
            'is_admin' => true, 'status' => User::STATUS_NORMAL,
        ]);
    }

    /**
     * @param  array<string, string>  $options
     */
    private function strategy(array $options): Strategy
    {
        return Strategy::create([
            'name' => 'Proxy policy', 'enabled' => true, 'options' => $options, 'modified_at' => 1,
        ]);
    }

    public function test_the_editor_never_echoes_a_stored_credential(): void
    {
        $strategy = $this->strategy([
            'proxy-password' => self::SECRET,
            'proxy-url' => 'http://proxy.example.com:3128',
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('admin.strategies.edit', $strategy))
            ->assertOk()
            ->assertSee('Stored — leave blank to keep')
            ->assertSee('Clear the stored value')
            // The field renders empty and says a value is stored instead of showing it.
            ->assertSee('type="password"', false)
            ->assertSee('name="clear_secret[]" value="proxy-password"', false);

        // Not in an input value, not in an attribute, not in the inline script: nowhere.
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
    }

    public function test_an_empty_credential_field_keeps_the_stored_value(): void
    {
        $strategy = $this->strategy(['proxy-password' => self::SECRET]);

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'Proxy policy', 'enabled' => 1,
                // What the browser posts for an untouched password field.
                'opt' => ['proxy-password' => ''],
            ])
            ->assertOk();

        $this->assertSame(self::SECRET, $strategy->fresh()->options['proxy-password']);
    }

    public function test_ticking_clear_removes_the_stored_credential(): void
    {
        $strategy = $this->strategy(['proxy-password' => self::SECRET, 'enable-audio' => 'N']);

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'Proxy policy', 'enabled' => 1,
                'opt' => ['proxy-password' => '', 'enable-audio' => 'N'],
                'clear_secret' => ['proxy-password'],
            ])
            ->assertOk();

        $options = $strategy->fresh()->options;
        $this->assertArrayNotHasKey('proxy-password', $options);
        $this->assertSame('N', $options['enable-audio']);
    }

    public function test_a_non_credential_field_is_still_cleared_by_an_empty_value(): void
    {
        $strategy = $this->strategy(['enable-audio' => 'N', 'proxy-password' => self::SECRET]);

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'Proxy policy', 'enabled' => 1,
                // "Default" for a normal control empties it; the credential is untouched.
                'opt' => ['enable-audio' => '', 'proxy-password' => ''],
            ])
            ->assertOk();

        $options = $strategy->fresh()->options;
        $this->assertArrayNotHasKey('enable-audio', $options);
        $this->assertSame(self::SECRET, $options['proxy-password']);
    }

    public function test_a_typed_credential_replaces_the_stored_one(): void
    {
        $strategy = $this->strategy(['proxy-password' => self::SECRET]);

        $this->actingAs($this->admin())
            ->putJson(route('admin.strategies.update', $strategy), [
                'name' => 'Proxy policy', 'enabled' => 1,
                'opt' => ['proxy-password' => 'rotated-secret'],
            ])
            ->assertOk();

        $this->assertSame('rotated-secret', $strategy->fresh()->options['proxy-password']);
    }

    public function test_ice_servers_is_a_credential_because_turn_entries_carry_one(): void
    {
        $this->assertTrue(StrategyOptionCatalog::isSensitive('ice-servers'));
        $this->assertTrue(StrategyOptionCatalog::isSensitive('proxy-password'));
        $this->assertTrue(StrategyOptionCatalog::isSensitive('default-connect-password'));
        $this->assertFalse(StrategyOptionCatalog::isSensitive('enable-audio'));
        $this->assertFalse(StrategyOptionCatalog::isSensitive('a-key-nobody-declared'));
    }

    public function test_the_options_column_is_encrypted_but_the_push_stays_plaintext(): void
    {
        $strategy = $this->strategy([
            'ice-servers' => '[{"urls":"turn:turn.example.com:3478","username":"rd","credential":"'.self::SECRET.'"}]',
        ]);

        $raw = (string) DB::table('strategies')->where('id', $strategy->id)->value('options');
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertStringNotContainsString('turn.example.com', $raw);

        // The client still receives the value it needs (a strategy push is not redacted: the
        // credential is the point of the option).
        $device = Device::create(['rustdesk_id' => 'secret-1', 'uuid' => 'secret-uuid-1', 'approved' => true]);
        $pushed = app(StrategyService::class)->heartbeatPayloadFor($device, $strategy->fresh(), 0);
        $pushed = (array) $pushed['strategy']['config_options'];
        $this->assertStringContainsString(self::SECRET, $pushed['ice-servers']);
    }
}
