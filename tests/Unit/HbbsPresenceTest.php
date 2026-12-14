<?php

namespace Tests\Unit;

use App\Support\Rendezvous\FrameCodec;
use App\Support\Rendezvous\HbbsPresence;
use App\Support\Rendezvous\RendezvousMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\RecordedConnector;
use Tests\TestCase;

/**
 * The rendezvous presence query, against recorded frames.
 *
 * The connector hands the client a socket pair whose far end already holds the response, so
 * the client's read is a real read and the test can inspect the bytes it wrote. That keeps
 * the test free of timing games while still exercising the framing, the bitmap parser, the
 * cache and the failure path rather than a mock of them.
 *
 * Responses are encoded here, not by RendezvousMessage: a parser checked against its own
 * encoder would agree with itself whatever the wire format says.
 */
class HbbsPresenceTest extends TestCase
{
    /** OnlineRequest for ["456789012"], derived from rendezvous.proto and bytes_codec.rs. */
    private const RECORDED_REQUEST = '38ba010b1209343536373839303132';

    private function varint(int $value): string
    {
        $out = '';
        while ($value > 0x7F) {
            $out .= chr(($value & 0x7F) | 0x80);
            $value >>= 7;
        }

        return $out.chr($value);
    }

    /** An OnlineResponse frame carrying exactly these state bytes. */
    private function responseFrame(string $states): string
    {
        $inner = "\x0A".$this->varint(strlen($states)).$states;
        $message = $this->varint((24 << 3) | 2).$this->varint(strlen($inner)).$inner;

        return FrameCodec::encode($message);
    }

    /**
     * @param  list<string>  $online
     */
    private function responseFor(array $peers, array $online): string
    {
        $bits = '';
        $byte = 0;

        foreach ($peers as $index => $peer) {
            if (in_array($peer, $online, true)) {
                $byte |= 0x01 << (7 - $index % 8);
            }

            if ($index % 8 === 7) {
                $bits .= chr($byte);
                $byte = 0;
            }
        }

        if (count($peers) % 8 !== 0) {
            $bits .= chr($byte);
        }

        return $this->responseFrame($bits);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function presence(RecordedConnector $connector, array $overrides = []): HbbsPresence
    {
        return new HbbsPresence(
            idServer: $overrides['idServer'] ?? 'hbbs.example.com:21116',
            enabled: $overrides['enabled'] ?? true,
            connector: $connector,
            ttlSeconds: $overrides['ttlSeconds'] ?? 30,
            chunkSize: $overrides['chunkSize'] ?? 128,
            connectTimeout: 0.2,
            readTimeout: 0.2,
            budgetSeconds: $overrides['budgetSeconds'] ?? 1.0,
        );
    }

    /** The peers listed in the request the client wrote. */
    private function requestedPeers(string $frame): array
    {
        $decoded = FrameCodec::decode($frame);
        $this->assertNotNull($decoded, 'the client did not write a complete frame');

        $union = RendezvousMessage::union($decoded[0]);
        $this->assertNotNull($union);
        $this->assertSame(RendezvousMessage::ONLINE_REQUEST, $union[0]);

        return $this->repeatedStringField($union[1], 2);
    }

    /**
     * Every length-delimited field with this number, read with a small protocol reader of
     * the test's own so the assertion does not lean on the encoder under test.
     *
     * @return list<string>
     */
    private function repeatedStringField(string $message, int $field): array
    {
        $out = [];
        $offset = 0;
        $length = strlen($message);

        while ($offset < $length) {
            $tag = $this->readVarint($message, $offset);
            if ($tag === null) {
                break;
            }

            $wire = $tag & 0x07;
            $number = $tag >> 3;

            if ($wire === 0) {
                if ($this->readVarint($message, $offset) === null) {
                    break;
                }

                continue;
            }

            if ($wire !== 2) {
                break;
            }

            $size = $this->readVarint($message, $offset);
            if ($size === null || $offset + $size > $length) {
                break;
            }

            if ($number === $field) {
                $out[] = substr($message, $offset, $size);
            }

            $offset += $size;
        }

        return $out;
    }

    private function readVarint(string $message, int &$offset): ?int
    {
        $value = 0;
        $shift = 0;
        $length = strlen($message);

        while ($offset < $length) {
            $byte = ord($message[$offset++]);
            $value |= ($byte & 0x7F) << $shift;

            if (($byte & 0x80) === 0) {
                return $value;
            }

            $shift += 7;
            if ($shift > 63) {
                return null;
            }
        }

        return null;
    }

    public function test_the_query_goes_to_the_rendezvous_port_minus_one_and_is_the_recorded_frame(): void
    {
        $connector = new RecordedConnector([$this->responseFrame("\x80")]);
        $presence = $this->presence($connector, ['idServer' => 'hbbs.example.com:21116']);

        $this->assertSame(['456789012' => true], $presence->presenceFor(['456789012']));

        $this->assertSame([['host' => 'hbbs.example.com', 'port' => 21115]], $connector->targets());
        $this->assertSame(self::RECORDED_REQUEST, bin2hex($connector->requestBytes()));
    }

    public function test_a_disabled_feature_never_opens_a_connection(): void
    {
        $connector = new RecordedConnector([$this->responseFrame("\x80")]);
        $presence = $this->presence($connector, ['enabled' => false]);

        $this->assertSame([], $presence->presenceFor(['456789012']));
        $this->assertSame(0, $connector->opened());
    }

    public function test_the_bitmap_is_read_in_the_order_the_peers_were_asked_about(): void
    {
        $peers = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10'];
        $connector = new RecordedConnector([$this->responseFor($peers, ['1', '3', '10'])]);
        $presence = $this->presence($connector);

        $states = $presence->presenceFor($peers);

        $this->assertTrue($states['1']);
        $this->assertFalse($states['2']);
        $this->assertTrue($states['3']);
        $this->assertFalse($states['9']);
        $this->assertTrue($states['10']);
        $this->assertCount(10, $states);
    }

    public function test_peers_are_queried_in_chunks(): void
    {
        $peers = ['1', '2', '3', '4', '5', '6', '7'];
        $connector = new RecordedConnector([
            $this->responseFor(['1', '2', '3'], ['2']),
            $this->responseFor(['4', '5', '6'], []),
            $this->responseFor(['7'], ['7']),
        ]);
        $presence = $this->presence($connector, ['chunkSize' => 3]);

        $states = $presence->presenceFor($peers);

        $this->assertSame(3, $connector->opened());
        $this->assertSame(
            [['1', '2', '3'], ['4', '5', '6'], ['7']],
            array_map(fn (int $i): array => $this->requestedPeers($connector->requestBytes($i)), [0, 1, 2]),
        );
        $this->assertSame(
            ['1' => false, '2' => true, '3' => false, '4' => false, '5' => false, '6' => false, '7' => true],
            $states,
        );
    }

    public function test_a_bitmap_shorter_than_the_peers_asked_about_is_no_answer(): void
    {
        // Nine peers need two bytes; one byte answers for eight of them.
        $connector = new RecordedConnector([$this->responseFrame("\xFF")]);
        Log::spy();

        $presence = $this->presence($connector);

        $this->assertSame([], $presence->presenceFor(['1', '2', '3', '4', '5', '6', '7', '8', '9']));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_answer_is_cached_for_the_window(): void
    {
        $connector = new RecordedConnector([
            $this->responseFrame("\x80"),
            $this->responseFrame("\x00"),
        ]);
        $presence = $this->presence($connector);

        $this->assertSame(['456789012' => true], $presence->presenceFor(['456789012']));
        $this->assertSame(['456789012' => true], $presence->presenceFor(['456789012']));
        $this->assertSame(1, $connector->opened());

        Cache::flush();

        $this->assertSame(['456789012' => false], $presence->presenceFor(['456789012']));
        $this->assertSame(2, $connector->opened());
    }

    public function test_a_failure_falls_back_to_unknown_and_is_logged_once(): void
    {
        $connector = new RecordedConnector(unreachable: true);
        Log::spy();

        $presence = $this->presence($connector);

        $this->assertSame([], $presence->presenceFor(['456789012']));
        $this->assertSame([], $presence->presenceFor(['456789012']));

        // One attempt, cached as a failure, and one warning however many pages ask.
        $this->assertSame(1, $connector->opened());
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_connection_that_closes_without_answering_is_no_answer(): void
    {
        $connector = new RecordedConnector(closeWithoutAnswer: true);
        Log::spy();

        $presence = $this->presence($connector);

        $this->assertSame([], $presence->presenceFor(['456789012']));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_an_exhausted_budget_does_not_connect_at_all(): void
    {
        $connector = new RecordedConnector([$this->responseFrame("\x80")]);
        $presence = $this->presence($connector, ['budgetSeconds' => 0.0]);

        $this->assertSame([], $presence->presenceFor(['456789012']));
        $this->assertSame(0, $connector->opened());
    }

    public function test_ids_that_cannot_be_peer_ids_are_never_sent(): void
    {
        $connector = new RecordedConnector([$this->responseFor(['123456789', 'abc-DEF_42'], ['123456789'])]);
        $presence = $this->presence($connector);

        $states = $presence->presenceFor(['123456789', 'not a peer id', '', str_repeat('9', 65), 'abc-DEF_42']);

        $this->assertSame(1, $connector->opened());
        $this->assertSame(['123456789', 'abc-DEF_42'], $this->requestedPeers($connector->requestBytes()));
        $this->assertSame(['123456789' => true, 'abc-DEF_42' => false], $states);
    }

    public function test_an_unparseable_id_server_answers_nothing_rather_than_guessing(): void
    {
        $connector = new RecordedConnector([$this->responseFrame("\x80")]);
        Log::spy();

        $presence = $this->presence($connector, ['idServer' => '']);

        $this->assertSame([], $presence->presenceFor(['456789012']));
        $this->assertSame(0, $connector->opened());
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_configured_switch_decides_whether_the_client_is_on(): void
    {
        config([
            'rustdesk.id_server' => 'hbbs.example.com:21116',
            'rustdesk.hbbs_presence.enabled' => false,
        ]);
        $this->assertFalse(HbbsPresence::fromConfig()->enabled());

        config(['rustdesk.hbbs_presence.enabled' => true]);
        $this->assertTrue(HbbsPresence::fromConfig()->enabled());
    }
}
