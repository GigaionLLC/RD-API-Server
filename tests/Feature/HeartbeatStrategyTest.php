<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Services\StrategyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The heartbeat strategy push must serialize `config_options` and `extra` as JSON objects.
 * The client deserializes both into HashMap<String,String> (sync.rs StrategyOptions); an empty
 * PHP array encodes as "[]", which fails serde and silently drops the whole strategy — the
 * client stores modified_at but never applies the options. Regression guard for that bug.
 */
class HeartbeatStrategyTest extends TestCase
{
    use RefreshDatabase;

    public function test_strategy_block_serializes_config_options_and_extra_as_objects(): void
    {
        $device = Device::create(['rustdesk_id' => 'hb-1', 'uuid' => 'u1', 'approved' => true]);
        $strategy = Strategy::create([
            'name' => 'Default Policy', 'enabled' => true,
            'options' => ['enable-keyboard' => 'N', 'enable-clipboard' => 'N'],
            'extra' => [], // empty — the exact case that used to encode as "[]"
            'modified_at' => 1782181674,
        ]);
        StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE,
            'target_id' => $device->id,
        ]);

        // Client's known timestamp differs → server must push the strategy.
        $res = $this->postJson('/api/heartbeat', ['id' => 'hb-1', 'uuid' => 'u1', 'modified_at' => 0]);
        $res->assertOk();

        $body = $res->getContent();
        $this->assertStringContainsString('"extra":{}', $body);          // object, not "[]"
        $this->assertStringNotContainsString('"extra":[]', $body);
        $this->assertStringContainsString('"config_options":{', $body);  // object
        $res->assertJsonPath('modified_at', StrategyService::pushVersion(
            ['enable-clipboard' => 'N', 'enable-keyboard' => 'N'],
            [],
        ));
        $res->assertJsonPath('strategy.config_options.enable-keyboard', 'N');
    }

    public function test_no_strategy_pushed_when_version_already_matches(): void
    {
        $device = Device::create(['rustdesk_id' => 'hb-2', 'uuid' => 'u2', 'approved' => true]);
        $strategy = Strategy::create([
            'name' => 'P', 'enabled' => true, 'options' => ['enable-audio' => 'N'], 'modified_at' => 555,
        ]);
        $this->assign($strategy, $device);

        $version = $this->heartbeat('hb-2', 'u2', 0)->json('modified_at');

        // Client already has this version → empty object ack, no strategy block.
        $res = $this->heartbeat('hb-2', 'u2', $version);
        $this->assertSame('{}', $res->getContent());
    }

    public function test_switching_strategies_clears_the_keys_only_the_old_one_set(): void
    {
        $device = Device::create(['rustdesk_id' => 'sw-1', 'uuid' => 'sw-u', 'approved' => true]);
        $a = Strategy::create(['name' => 'A', 'enabled' => true, 'modified_at' => 100,
            'options' => ['enable-audio' => 'N', 'enable-clipboard' => 'N']]);
        // Saved in the very same second as A: the old save-time version could not tell them apart.
        $b = Strategy::create(['name' => 'B', 'enabled' => true, 'modified_at' => 100,
            'options' => ['enable-clipboard' => 'Y', 'enable-keyboard' => 'N']]);
        $assignment = $this->assign($a, $device);

        $first = $this->heartbeat('sw-1', 'sw-u', 0);
        $first->assertJsonPath('strategy.config_options.enable-audio', 'N');
        $versionA = (int) $first->json('modified_at');

        $assignment->update(['strategy_id' => $b->id]);

        $second = $this->heartbeat('sw-1', 'sw-u', $versionA);
        $this->assertNotSame($versionA, (int) $second->json('modified_at'), 'A strategy switch must change the version.');
        $this->assertSame(
            ['enable-audio' => '', 'enable-clipboard' => 'Y', 'enable-keyboard' => 'N'],
            $this->sorted($second->json('strategy.config_options')),
            'enable-audio was only set by A, so it must be cleared with "".',
        );

        // Once the client confirms B, the clear is done and the managed set shrinks.
        $this->assertSame('{}', $this->heartbeat('sw-1', 'sw-u', (int) $second->json('modified_at'))->getContent());
        $this->assertSame(['enable-clipboard', 'enable-keyboard'], $device->fresh()->strategy_managed_keys);
    }

    public function test_a_lost_push_resends_the_clears(): void
    {
        $device = Device::create(['rustdesk_id' => 'lost-1', 'uuid' => 'lost-u', 'approved' => true]);
        $a = Strategy::create(['name' => 'A', 'enabled' => true, 'modified_at' => 1,
            'options' => ['enable-audio' => 'N']]);
        $assignment = $this->assign($a, $device);
        $versionA = (int) $this->heartbeat('lost-1', 'lost-u', 0)->json('modified_at');

        $assignment->delete();

        // The response never reached the client: it heartbeats again with the old version.
        $this->heartbeat('lost-1', 'lost-u', $versionA)->assertJsonPath('strategy.config_options.enable-audio', '');
        $this->heartbeat('lost-1', 'lost-u', $versionA)->assertJsonPath('strategy.config_options.enable-audio', '');
    }

    public function test_removing_the_assignment_clears_every_managed_key(): void
    {
        $device = Device::create(['rustdesk_id' => 'rm-1', 'uuid' => 'rm-u', 'approved' => true]);
        $strategy = Strategy::create(['name' => 'Locked', 'enabled' => true, 'modified_at' => 1,
            // api-server is deny-listed by 1.5.3+ clients; clearing it on an older client would cut
            // the device off this server, so it is never cleared.
            'options' => ['enable-audio' => 'N', 'enable-file-transfer' => 'N', 'api-server' => 'https://api.example.com'],
            'extra' => ['note' => 'x']]);
        $assignment = $this->assign($strategy, $device);
        $version = (int) $this->heartbeat('rm-1', 'rm-u', 0)->json('modified_at');

        $assignment->delete();

        $res = $this->heartbeat('rm-1', 'rm-u', $version);
        $this->assertSame(
            ['enable-audio' => '', 'enable-file-transfer' => ''],
            $this->sorted($res->json('strategy.config_options')),
        );
        $this->assertStringContainsString('"extra":{}', $res->getContent());
        $cleared = (int) $res->json('modified_at');
        $this->assertNotSame($version, $cleared);

        // Confirmed: nothing applies and nothing is managed any more, so the device goes quiet.
        $this->assertSame('{}', $this->heartbeat('rm-1', 'rm-u', $cleared)->getContent());
        $this->assertSame([], $device->fresh()->strategy_managed_keys);
        $this->assertSame('{}', $this->heartbeat('rm-1', 'rm-u', $cleared)->getContent());
    }

    public function test_setting_a_key_back_to_default_clears_it(): void
    {
        $device = Device::create(['rustdesk_id' => 'def-1', 'uuid' => 'def-u', 'approved' => true]);
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'modified_at' => 1,
            'options' => ['enable-audio' => 'N', 'enable-camera' => 'N']]);
        $this->assign($strategy, $device);
        $version = (int) $this->heartbeat('def-1', 'def-u', 0)->json('modified_at');

        $strategy->update(['options' => ['enable-camera' => 'N']]);

        $this->assertSame(
            ['enable-audio' => '', 'enable-camera' => 'N'],
            $this->sorted($this->heartbeat('def-1', 'def-u', $version)->json('strategy.config_options')),
        );
    }

    public function test_two_saves_in_one_second_still_change_the_version(): void
    {
        $device = Device::create(['rustdesk_id' => 'fast-1', 'uuid' => 'fast-u', 'approved' => true]);
        $strategy = Strategy::create(['name' => 'P', 'enabled' => true, 'modified_at' => 1000,
            'options' => ['enable-audio' => 'N']]);
        $this->assign($strategy, $device);
        $first = (int) $this->heartbeat('fast-1', 'fast-u', 0)->json('modified_at');

        // Second save, same modified_at (same second), different content.
        $strategy->update(['options' => ['enable-audio' => 'Y'], 'modified_at' => 1000]);

        $res = $this->heartbeat('fast-1', 'fast-u', $first);
        $res->assertJsonPath('strategy.config_options.enable-audio', 'Y');
        $this->assertNotSame($first, (int) $res->json('modified_at'));
    }

    public function test_a_device_with_no_strategy_and_nothing_managed_gets_no_push(): void
    {
        Device::create(['rustdesk_id' => 'none-1', 'uuid' => 'none-u', 'approved' => true]);

        $this->assertSame('{}', $this->heartbeat('none-1', 'none-u', 0)->getContent());
        $this->assertSame('{}', $this->heartbeat('none-1', 'none-u', 12345)->getContent());
    }

    public function test_a_device_from_before_the_upgrade_is_cleared_from_the_strategy_it_last_applied(): void
    {
        // Pre-upgrade: the client stored the strategy's save time as its version, and the
        // device row has no managed-key list yet.
        $device = Device::create(['rustdesk_id' => 'old-1', 'uuid' => 'old-u', 'approved' => true]);
        $this->assertNull($device->strategy_managed_keys);
        Strategy::create(['name' => 'Old', 'enabled' => true, 'modified_at' => 1700000000,
            'options' => ['enable-audio' => 'N']]);

        // It is no longer assigned anywhere; the client still reports the old save time.
        $this->heartbeat('old-1', 'old-u', 1700000000)
            ->assertJsonPath('strategy.config_options.enable-audio', '');
    }

    public function test_push_version_is_stable_and_order_independent(): void
    {
        $a = StrategyService::pushVersion(['b' => '1', 'a' => '2'], ['x' => 'y']);
        $b = StrategyService::pushVersion(['a' => '2', 'b' => '1'], ['x' => 'y']);

        $this->assertSame($a, $b);
        $this->assertGreaterThan(0, $a);
        $this->assertLessThan(2 ** 53, $a);
        $this->assertNotSame($a, StrategyService::pushVersion(['a' => '2', 'b' => '1'], []));
        $this->assertNotSame($a, StrategyService::pushVersion(['a' => '2', 'b' => ''], ['x' => 'y']));
    }

    private function assign(Strategy $strategy, Device $device): StrategyAssignment
    {
        return StrategyAssignment::create([
            'strategy_id' => $strategy->id,
            'target_type' => StrategyAssignment::TARGET_DEVICE,
            'target_id' => $device->id,
        ]);
    }

    private function heartbeat(string $id, string $uuid, int $version): TestResponse
    {
        return $this->postJson('/api/heartbeat', ['id' => $id, 'uuid' => $uuid, 'modified_at' => $version])->assertOk();
    }

    /**
     * @param  array<string, string>  $map
     * @return array<string, string>
     */
    private function sorted(array $map): array
    {
        ksort($map);

        return $map;
    }
}
