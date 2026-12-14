<?php

namespace App\Support\Rendezvous;

use LengthException;
use UnexpectedValueException;

/**
 * The RustDesk frame header: a little-endian length whose low two bits carry the header width.
 *
 * hbb_common/src/bytes_codec.rs writes the payload length shifted left by two, with the number
 * of header bytes minus one in the low bits (`(len << 2) | 0`, up to four bytes). Everything
 * RustDesk sends over TCP uses it — the rendezvous protocol on 21116, the NAT-test and online
 * ports on 21115, and the relay port on 21117 — so the online query and the relay probe share
 * this class rather than each rolling its own length prefix.
 *
 * Deliberately a pure function pair with no I/O: the recorded frames in the tests exercise the
 * same code the probes use, which is only meaningful if nothing else is in the way.
 */
final class FrameCodec
{
    /** Largest payload the four-byte header can describe (30 bits). */
    public const MAX_PAYLOAD = 0x3FFFFFFF;

    /**
     * A frame as it goes on the wire.
     */
    public static function encode(string $payload): string
    {
        $length = strlen($payload);

        if ($length <= 0x3F) {
            return chr($length << 2).$payload;
        }

        if ($length <= 0x3FFF) {
            return pack('v', ($length << 2) | 0x1).$payload;
        }

        if ($length <= 0x3FFFFF) {
            $head = ($length << 2) | 0x2;

            return pack('v', $head & 0xFFFF).chr(($head >> 16) & 0xFF).$payload;
        }

        if ($length <= self::MAX_PAYLOAD) {
            return pack('V', ($length << 2) | 0x3).$payload;
        }

        throw new LengthException('frame payload exceeds the four-byte header');
    }

    /**
     * One frame out of a buffer, or null when the buffer does not hold all of it yet.
     *
     * @return array{0: string, 1: int}|null the payload and the offset just past the frame
     */
    public static function decode(string $buffer, int $offset = 0): ?array
    {
        $available = strlen($buffer) - $offset;
        if ($available <= 0) {
            return null;
        }

        $width = (ord($buffer[$offset]) & 0x03) + 1;
        if ($available < $width) {
            return null;
        }

        $length = 0;
        for ($i = 0; $i < $width; $i++) {
            $length |= ord($buffer[$offset + $i]) << (8 * $i);
        }
        $length >>= 2;

        if ($available < $width + $length) {
            return null;
        }

        return [substr($buffer, $offset + $width, $length), $offset + $width + $length];
    }

    /**
     * The declared payload length of the frame starting at $offset, or null when the header
     * itself is incomplete. Callers use it to refuse an implausible frame before buffering it.
     */
    public static function declaredLength(string $buffer, int $offset = 0): ?int
    {
        $available = strlen($buffer) - $offset;
        if ($available <= 0) {
            return null;
        }

        $width = (ord($buffer[$offset]) & 0x03) + 1;
        if ($available < $width) {
            return null;
        }

        $length = 0;
        for ($i = 0; $i < $width; $i++) {
            $length |= ord($buffer[$offset + $i]) << (8 * $i);
        }

        return $length >> 2;
    }

    /**
     * Whether a length is plausible for the protocol we speak, so a broken or hostile peer
     * cannot make us allocate hundreds of megabytes for a response that is a few bytes long.
     */
    public static function assertWithinCap(int $length, int $cap): void
    {
        if ($length > $cap) {
            throw new UnexpectedValueException('frame declares '.$length.' bytes, cap is '.$cap);
        }
    }
}
