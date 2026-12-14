<?php

namespace Tests\Unit;

use App\Support\ClientVersion;
use App\Support\IceServers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading a client version, and reading the ICE server list, the way the RustDesk client does.
 *
 * Both parsers answer a question the console shows next to a control ("how many devices ignore
 * this?", "will the client accept this value?"), so a lenient parser here would make the console
 * confidently wrong.
 */
class ClientVersionTest extends TestCase
{
    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function versions(): array
    {
        return [
            'plain release' => ['1.5.3', '1.5.3'],
            'two segments' => ['1.5', '1.5'],
            'leading v' => ['v1.6.0', '1.6.0'],
            'build suffix' => ['1.5.3-37-gabcdef', '1.5.3'],
            'four segments' => ['1.5.3.1', '1.5.3.1'],
            'empty' => ['', null],
            'null' => [null, null],
            'not a version' => ['nightly', null],
            'commit hash' => ['a0c0963c', null],
        ];
    }

    #[DataProvider('versions')]
    public function test_it_normalises_a_reported_version(?string $reported, ?string $expected): void
    {
        $this->assertSame($expected, ClientVersion::normalize($reported));
    }

    public function test_it_compares_against_a_floor_version(): void
    {
        $this->assertTrue(ClientVersion::atLeast('1.5.3', '1.5.3'));
        $this->assertTrue(ClientVersion::atLeast('1.5.4', '1.5.3'));
        $this->assertTrue(ClientVersion::atLeast('v1.10.0', '1.5.3'));
        $this->assertFalse(ClientVersion::atLeast('1.5.2', '1.5.3'));
        $this->assertFalse(ClientVersion::atLeast('1.4.9', '1.5.3'));
        // An unknown version is never "new enough": claiming it would hide an affected device.
        $this->assertFalse(ClientVersion::atLeast(null, '1.5.3'));
        $this->assertFalse(ClientVersion::atLeast('nightly', '1.5.3'));
    }

    public function test_the_public_stun_preset_is_a_valid_list(): void
    {
        $this->assertTrue(IceServers::isValid(IceServers::PUBLIC_STUN));
        $this->assertCount(2, IceServers::parse(IceServers::PUBLIC_STUN)['entries']);
        $this->assertSame('', IceServers::presetValue(IceServers::PRESET_DEFAULT));
        // A custom TURN entry is not a value: it only changes the editor's guidance.
        $this->assertNull(IceServers::presetValue(IceServers::PRESET_CUSTOM_TURN));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function iceLists(): array
    {
        return [
            'empty means client defaults' => ['', true],
            'plain stun' => ['stun:stun.example.com:3478', true],
            'stuns with default port' => ['stuns:stun.example.com', true],
            'turn with credentials' => ['turn://user:pass@turn.example.com:3478', true],
            'turns with credentials' => ['turns://user:pass@turn.example.com:5349', true],
            'transport query' => ['turn:turn.example.com:3478?transport=tcp', false],
            'bracketed ipv6' => ['stun:[2001:db8::1]:3478', true],
            'unknown scheme' => ['http://stun.example.com', false],
            'bare host' => ['stun.example.com:3478', false],
            'turn without credentials' => ['turn:turn.example.com:3478', false],
            'stun with credentials' => ['stun://user:pass@stun.example.com:3478', false],
            'bad port' => ['stun:stun.example.com:99999', false],
            'unbracketed ipv6' => ['stun:2001:db8::1:3478', false],
            'two entries' => ['stun:stun.example.com:3478,stun:stun2.example.com:3478', true],
            'empty entry ignored' => ['stun:stun.example.com:3478,,', true],
            'space inside' => ['stun:stun .example.com', false],
        ];
    }

    #[DataProvider('iceLists')]
    public function test_it_accepts_only_lists_the_client_can_read(string $value, bool $valid): void
    {
        $this->assertSame($valid, IceServers::isValid($value));
    }

    public function test_a_turn_only_list_warns_that_the_client_adds_its_own_stun_servers(): void
    {
        $parsed = IceServers::parse('turn://user:pass@turn.example.com:3478');

        $this->assertSame([], $parsed['errors']);
        $this->assertCount(1, $parsed['warnings']);
        $this->assertStringContainsString('STUN', $parsed['warnings'][0]);
    }

    public function test_it_reports_the_entry_number_and_never_the_value(): void
    {
        $parsed = IceServers::parse('stun:stun.example.com,http://oops,turn:turn.example.com:3478');

        $this->assertCount(2, $parsed['errors']);
        $this->assertStringStartsWith('Entry 2:', $parsed['errors'][0]);
        $this->assertStringStartsWith('Entry 3:', $parsed['errors'][1]);
        // Credentials never come back in an error message, which ends up in the browser and logs.
        $this->assertStringNotContainsString('oops', implode(' ', $parsed['errors']));
    }

    public function test_it_limits_the_list_size(): void
    {
        $nine = implode(',', array_fill(0, 9, 'stun:stun.example.com:3478'));

        $this->assertFalse(IceServers::isValid($nine));
        $this->assertNotSame([], IceServers::parse($nine)['errors']);
    }

    public function test_stun_entries_are_separated_from_turn_entries_for_the_probe(): void
    {
        $entries = IceServers::stunEntries('stun:stun.example.com:3478,turn://user:pass@turn.example.com:3478');

        $this->assertCount(1, $entries);
        $this->assertSame('stun.example.com', $entries[0]['host']);
        $this->assertSame(3478, $entries[0]['port']);
    }
}
