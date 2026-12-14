<?php

namespace Tests\Unit;

use App\Support\Rendezvous\Endpoint;
use App\Support\Rendezvous\FrameCodec;
use App\Support\Rendezvous\RendezvousMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

/**
 * The wire format both probes speak, pinned to the RustDesk sources that define it.
 *
 * `hbb_common/src/bytes_codec.rs` writes the length of a payload shifted left by two, with
 * the width of the header minus one in the low bits; `hbb_common/protos/rendezvous.proto`
 * numbers the messages this application sends inside the `RendezvousMessage` oneof. The
 * hex strings below are derived from those two files, field by field — the derivation is in
 * each assertion, because a frame that is one byte off is not a frame hbbs will answer.
 */
class RendezvousProtocolTest extends TestCase
{
    /**
     * The header widths from bytes_codec.rs, at the boundary of each.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public static function headerProvider(): array
    {
        return [
            // (len << 2) | 0 — a single byte for 0..=0x3F
            'one byte, 63' => [0x3F, 'fc'],
            // (len << 2) | 1 — little-endian u16 for 0x40..=0x3FFF
            'two bytes, 64' => [0x40, '0101'],
            'two bytes, 16383' => [0x3FFF, 'fdff'],
            // three bytes for 0x4000..=0x3FFFFF
            'three bytes, 16384' => [0x4000, '020001'],
            'three bytes, 4194303' => [0x3FFFFF, 'feffff'],
            // four bytes for 0x400000..=0x3FFF_FFFF
            'four bytes, 4194304' => [0x400000, '03000001'],
        ];
    }

    #[DataProvider('headerProvider')]
    public function test_the_frame_header_matches_bytes_codec(int $length, string $expectedHex): void
    {
        $frame = FrameCodec::encode(str_repeat('x', $length));
        $header = intdiv(strlen($expectedHex), 2);

        $this->assertSame($expectedHex, bin2hex(substr($frame, 0, $header)));
        $this->assertSame($length, strlen($frame) - $header);
    }

    public function test_a_frame_split_across_reads_decodes_once_it_is_complete(): void
    {
        $frame = FrameCodec::encode('hello');

        $this->assertNull(FrameCodec::decode(''));
        $this->assertNull(FrameCodec::decode(substr($frame, 0, 1)));
        $this->assertNull(FrameCodec::decode(substr($frame, 0, 5)));
        $this->assertSame(['hello', 6], FrameCodec::decode($frame));
    }

    public function test_two_frames_in_one_buffer_decode_in_order(): void
    {
        $buffer = FrameCodec::encode('first').FrameCodec::encode('second');

        $one = FrameCodec::decode($buffer);
        $this->assertSame('first', $one[0]);

        $two = FrameCodec::decode($buffer, $one[1]);
        $this->assertSame('second', $two[0]);
        $this->assertSame(strlen($buffer), $two[1]);
    }

    public function test_a_declared_length_can_be_refused_before_the_payload_is_buffered(): void
    {
        // A four-byte header with every length bit set: (0xFFFFFFFF >> 2) bytes, which no
        // response in this protocol could ever be.
        $header = "\xFF\xFF\xFF\xFF";

        $this->assertSame(FrameCodec::MAX_PAYLOAD, FrameCodec::declaredLength($header));

        $this->expectException(UnexpectedValueException::class);
        FrameCodec::assertWithinCap((int) FrameCodec::declaredLength($header), 262144);
    }

    public function test_the_online_request_is_the_recorded_frame(): void
    {
        // OnlineRequest { id = 1, peers = 2 } inside RendezvousMessage { online_request = 23 }.
        //   peers: tag (2 << 3) | 2 = 0x12, length 9, then the id
        //   envelope: tag (23 << 3) | 2 = 186 = 0xBA 0x01, length 0x0B
        //   frame: 14 payload bytes -> 14 << 2 = 0x38
        $this->assertSame(
            '38ba010b1209343536373839303132',
            bin2hex(FrameCodec::encode(RendezvousMessage::onlineRequest('', ['456789012']))),
        );
    }

    public function test_the_querying_id_is_sent_only_when_one_is_known(): void
    {
        // Same message with id = 1 set: an extra field 1 ("me"), four bytes longer.
        //   inner: 0x0A 0x02 "me" + 0x12 0x09 <id> = 15 bytes = 0x0F
        //   envelope: 0xBA 0x01 0x0F + inner = 18 payload bytes -> 18 << 2 = 0x48
        $this->assertSame(
            '48ba010f0a026d651209343536373839303132',
            bin2hex(FrameCodec::encode(RendezvousMessage::onlineRequest('me', ['456789012']))),
        );
    }

    public function test_the_online_response_is_the_recorded_frame(): void
    {
        // OnlineResponse { states = 1 } inside RendezvousMessage { online_response = 24 }:
        //   states: tag 0x0A, length 2, 0xA0 0x40
        //   envelope: tag (24 << 3) | 2 = 194 = 0xC2 0x01, length 4
        //   frame: 7 payload bytes -> 7 << 2 = 0x1C
        $frame = "\x1C\xC2\x01\x04\x0A\x02\xA0\x40";

        $decoded = FrameCodec::decode($frame);
        $this->assertNotNull($decoded);
        [$message, $end] = $decoded;

        $this->assertSame(strlen($frame), $end);
        $this->assertSame('c201040a02a040', bin2hex($message));
        $this->assertSame("\xA0\x40", RendezvousMessage::onlineResponseStates($message));
    }

    public function test_the_bitmap_is_read_most_significant_bit_first(): void
    {
        $ids = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10'];

        // 0xA0 = 1010 0000 -> the first and third peer; 0x40 = 0100 0000 -> the tenth.
        $states = RendezvousMessage::statesFor($ids, "\xA0\x40");

        $this->assertSame(
            ['1' => true, '2' => false, '3' => true, '4' => false, '5' => false, '6' => false, '7' => false, '8' => false, '9' => false, '10' => true],
            $states,
        );

        $this->assertSame(0, RendezvousMessage::requiredStateBytes(0));
        $this->assertSame(1, RendezvousMessage::requiredStateBytes(1));
        $this->assertSame(1, RendezvousMessage::requiredStateBytes(8));
        $this->assertSame(2, RendezvousMessage::requiredStateBytes(9));
    }

    public function test_a_message_that_is_not_an_online_response_is_ignored(): void
    {
        // KeyExchange { keys = 1, version = 2 } inside RendezvousMessage { key_exchange = 25 }:
        // tag (25 << 3) | 2 = 202 = 0xCA 0x01, payload 0x0A 0x01 'k'; 6 bytes -> 0x18.
        $frame = "\x18\xCA\x01\x03\x0A\x01\x6B";
        $decoded = FrameCodec::decode($frame);
        $this->assertNotNull($decoded);

        $this->assertNull(RendezvousMessage::onlineResponseStates($decoded[0]));
        $this->assertSame([25, "\x0A\x01k"], RendezvousMessage::union($decoded[0]));
    }

    public function test_a_truncated_envelope_is_rejected_rather_than_guessed(): void
    {
        $this->assertNull(RendezvousMessage::onlineResponseStates("\xC2\x01\x04\x0A\x02\xA0"));
        $this->assertNull(RendezvousMessage::onlineResponseStates("\xC2"));
        $this->assertNull(RendezvousMessage::onlineResponseStates(''));
    }

    public function test_a_relay_refusal_reason_is_read_back(): void
    {
        // RelayResponse { refuse_reason = 6 } inside RendezvousMessage { relay_response = 19 }:
        //   refuse_reason: tag (6 << 3) | 2 = 0x32, length 4, "busy"
        //   envelope: tag (19 << 3) | 2 = 154 = 0x9A 0x01, length 6
        $message = "\x9A\x01\x06\x32\x04busy";

        $this->assertSame('busy', RendezvousMessage::relayRefusal($message));
        $this->assertNull(RendezvousMessage::relayRefusal("\x18\xCA\x01\x03\x0A\x01k"));
    }

    public function test_endpoints_are_read_as_configured_and_never_guessed(): void
    {
        $this->assertSame(['host' => 'hbbs', 'port' => 21116], Endpoint::parse('hbbs', 21116));
        $this->assertSame(['host' => 'hbbs', 'port' => 21116], Endpoint::parse('ws://hbbs:21116/', 0));
        $this->assertSame(['host' => 'fd00::5', 'port' => 21116], Endpoint::parse('[fd00::5]:21116'));
        $this->assertSame(['host' => 'fd00::5', 'port' => 21116], Endpoint::parse('fd00::5', 21116));
        $this->assertSame('[fd00::5]:21116', Endpoint::format('fd00::5', 21116));
        $this->assertSame('hbbs:21116', Endpoint::format('hbbs', 21116));

        $this->assertNull(Endpoint::parse('', 21116));
        $this->assertNull(Endpoint::parse('[fd00::5', 21116));
        $this->assertNull(Endpoint::parse('hbbs:not-a-port', 0));
        $this->assertNull(Endpoint::parse('hbbs:0', 0));
        $this->assertNull(Endpoint::parse('https://hbbs:21116/path', 0));

        $this->assertTrue(Endpoint::isLoopback('127.0.0.1'));
        $this->assertTrue(Endpoint::isLoopback('localhost'));
        $this->assertTrue(Endpoint::isLoopback('[::1]'));
        $this->assertFalse(Endpoint::isLoopback('hbbr'));
        $this->assertTrue(Endpoint::isUnspecified('0.0.0.0'));
        $this->assertTrue(Endpoint::isUnspecified('::'));
        $this->assertFalse(Endpoint::isUnspecified('hbbr'));
    }
}
