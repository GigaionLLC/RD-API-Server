<?php

namespace App\Support\Rendezvous;

/**
 * The three protocol-buffer messages this application speaks, hand-encoded.
 *
 * The spec is hbb_common/protos/rendezvous.proto. `RendezvousMessage` is a `oneof`, so every
 * message on the wire is exactly one length-delimited field of the envelope — a tag and a
 * length, nothing more. That is small enough that generated bindings would be a dependency
 * (google/protobuf, and protoc in the build) earning their keep for three messages, two of
 * which we only write. The reader is therefore deliberately partial: it understands varints
 * and length-delimited fields, which is everything these messages contain, and rejects what
 * it does not understand instead of guessing.
 *
 * Field numbers, from rendezvous.proto:
 *   RequestRelay = 18, RelayResponse = 19, OnlineRequest = 23, OnlineResponse = 24
 */
final class RendezvousMessage
{
    public const REQUEST_RELAY = 18;

    public const RELAY_RESPONSE = 19;

    public const ONLINE_REQUEST = 23;

    public const ONLINE_RESPONSE = 24;

    public const KEY_EXCHANGE = 25;

    /**
     * `OnlineRequest { string id = 1; repeated string peers = 2; }`.
     *
     * @param  list<string>  $peers
     */
    public static function onlineRequest(string $id, array $peers): string
    {
        $request = '';
        if ($id !== '') {
            $request .= self::stringField(1, $id);
        }
        foreach ($peers as $peer) {
            $request .= self::stringField(2, $peer);
        }

        return self::messageField(self::ONLINE_REQUEST, $request);
    }

    /**
     * `RequestRelay { string id = 1; string uuid = 2; ... }`.
     *
     * The relay pairs the two sides of a session by uuid, and the client's own relay request
     * carries the server's public key in `licence_key` (src/client.rs `create_relay`), which
     * is what the probe sends too.
     */
    public static function requestRelay(
        string $id,
        string $uuid,
        string $licenceKey = '',
        string $relayServer = '',
        bool $secure = false,
        int $connType = 0,
    ): string {
        $request = self::stringField(1, $id).self::stringField(2, $uuid);
        if ($relayServer !== '') {
            $request .= self::stringField(4, $relayServer);
        }
        if ($secure) {
            $request .= self::varintField(5, 1);
        }
        if ($licenceKey !== '') {
            $request .= self::stringField(6, $licenceKey);
        }
        if ($connType !== 0) {
            $request .= self::varintField(7, $connType);
        }

        return self::messageField(self::REQUEST_RELAY, $request);
    }

    /**
     * The oneof field a `RendezvousMessage` carries.
     *
     * @return array{0: int, 1: string}|null the field number and its payload, null when the
     *                                       bytes are not a well-formed envelope
     */
    public static function union(string $message): ?array
    {
        $offset = 0;
        $length = strlen($message);
        $found = null;

        while ($offset < $length) {
            $tag = self::readVarint($message, $offset);
            if ($tag === null) {
                return null;
            }

            $field = $tag >> 3;
            if ($field === 0) {
                return null;
            }

            switch ($tag & 0x07) {
                case 0: // varint
                    if (self::readVarint($message, $offset) === null) {
                        return null;
                    }
                    break;

                case 1: // fixed64
                    $offset += 8;
                    break;

                case 2: // length-delimited
                    $size = self::readVarint($message, $offset);
                    if ($size === null || $offset + $size > $length) {
                        return null;
                    }
                    if ($found === null) {
                        $found = [$field, substr($message, $offset, $size)];
                    }
                    $offset += $size;
                    break;

                case 5: // fixed32
                    $offset += 4;
                    break;

                default: // groups and unknown wire types are not part of this protocol
                    return null;
            }

            if ($offset > $length) {
                return null;
            }
        }

        return $found;
    }

    /**
     * The state bitmap from an `OnlineResponse { bytes states = 1; }`, or null when the message
     * is something else (a KeyExchange, for instance, which the server may send first).
     */
    public static function onlineResponseStates(string $message): ?string
    {
        $union = self::union($message);
        if ($union === null || $union[0] !== self::ONLINE_RESPONSE) {
            return null;
        }

        return self::bytesField($union[1], 1);
    }

    /**
     * The refusal reason from a `RelayResponse { ... string refuse_reason = 6; }`, or null.
     *
     * Only used to turn "nothing came back" into the reason the relay gave, when it gives one.
     */
    public static function relayRefusal(string $message): ?string
    {
        $union = self::union($message);
        if ($union === null || $union[0] !== self::RELAY_RESPONSE) {
            return null;
        }

        $reason = self::bytesField($union[1], 6);

        return $reason === null || $reason === '' ? null : $reason;
    }

    /**
     * States are one bit per requested peer, most significant bit first, rounded up to whole
     * bytes — 0 peers means 0 bytes (src/client.rs `query_online_states_`).
     *
     * @param  list<string>  $ids
     * @return array<string, bool>
     */
    public static function statesFor(array $ids, string $states): array
    {
        $out = [];
        foreach ($ids as $index => $id) {
            $byte = intdiv($index, 8);
            $bit = 0x01 << (7 - $index % 8);
            $out[$id] = isset($states[$byte]) && (ord($states[$byte]) & $bit) === $bit;
        }

        return $out;
    }

    /** How many bytes `statesFor` needs to answer for this many ids. */
    public static function requiredStateBytes(int $idCount): int
    {
        return intdiv($idCount + 7, 8);
    }

    private static function stringField(int $field, string $value): string
    {
        return self::varint(($field << 3) | 0x02).self::varint(strlen($value)).$value;
    }

    private static function messageField(int $field, string $payload): string
    {
        return self::stringField($field, $payload);
    }

    private static function varintField(int $field, int $value): string
    {
        return self::varint($field << 3).self::varint($value);
    }

    /** The first length-delimited field with this number, or null. */
    private static function bytesField(string $message, int $field): ?string
    {
        $offset = 0;
        $length = strlen($message);

        while ($offset < $length) {
            $tag = self::readVarint($message, $offset);
            if ($tag === null) {
                return null;
            }

            $number = $tag >> 3;
            $wire = $tag & 0x07;

            if ($wire === 0) {
                if (self::readVarint($message, $offset) === null) {
                    return null;
                }

                continue;
            }

            if ($wire === 1) {
                $offset += 8;

                continue;
            }

            if ($wire === 2) {
                $size = self::readVarint($message, $offset);
                if ($size === null || $offset + $size > $length) {
                    return null;
                }
                if ($number === $field) {
                    return substr($message, $offset, $size);
                }
                $offset += $size;

                continue;
            }

            if ($wire === 5) {
                $offset += 4;

                continue;
            }

            return null;
        }

        return null;
    }

    private static function varint(int $value): string
    {
        $out = '';
        while ($value > 0x7F) {
            $out .= chr(($value & 0x7F) | 0x80);
            $value >>= 7;
        }

        return $out.chr($value);
    }

    private static function readVarint(string $buffer, int &$offset): ?int
    {
        $value = 0;
        $shift = 0;
        $limit = strlen($buffer);

        while ($offset < $limit) {
            $byte = ord($buffer[$offset++]);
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
}
