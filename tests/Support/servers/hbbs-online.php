<?php

/**
 * A stand-in for hbbs's online-query endpoint, for tests only.
 *
 * Like the real one it listens on TCP, reads one framed `OnlineRequest`, and answers with a
 * framed `OnlineResponse` whose bitmap covers the peers it was told to expect. The response
 * is encoded here by hand rather than with `RendezvousMessage`, so the parser under test is
 * checked against the wire format instead of against itself:
 *
 *   OnlineResponse { bytes states = 1; }        -> 0A <len> <states>
 *   RendezvousMessage { OnlineResponse = 24; }  -> tag 194 = C2 01, then <len> <payload>
 *   frame                                       -> (len << 2) | header width - 1
 *
 * Usage: php hbbs-online.php <expected-peer-ids-csv> <online-peer-ids-csv>
 */
require dirname(__DIR__, 3).'/vendor/autoload.php';

use App\Support\Rendezvous\FrameCodec;

function varint(int $value): string
{
    $out = '';
    while ($value > 0x7F) {
        $out .= chr(($value & 0x7F) | 0x80);
        $value >>= 7;
    }

    return $out.chr($value);
}

$expected = array_values(array_filter(explode(',', $argv[1] ?? ''), fn (string $id): bool => $id !== ''));
$online = array_values(array_filter(explode(',', $argv[2] ?? ''), fn (string $id): bool => $id !== ''));

$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, 'bind failed: '.$error."\n");
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
fwrite(STDOUT, 'READY '.$port."\n");
fflush(STDOUT);

while (true) {
    $connection = @stream_socket_accept($server, 20);
    if ($connection === false) {
        break;
    }

    stream_set_timeout($connection, 3);

    $buffer = '';
    $request = null;
    while ($request === null) {
        $chunk = fread($connection, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }

        $buffer .= $chunk;
        $frame = FrameCodec::decode($buffer);
        if ($frame !== null) {
            $request = $frame[0];
        }
    }

    if ($request === null) {
        fclose($connection);

        continue;
    }

    $bits = '';
    $byte = 0;
    foreach ($expected as $index => $id) {
        if (in_array($id, $online, true)) {
            $byte |= 0x01 << (7 - $index % 8);
        }
        if ($index % 8 === 7) {
            $bits .= chr($byte);
            $byte = 0;
        }
    }
    if (count($expected) % 8 !== 0) {
        $bits .= chr($byte);
    }

    $inner = "\x0A".varint(strlen($bits)).$bits;
    $message = varint((24 << 3) | 2).varint(strlen($inner)).$inner;

    fwrite($connection, FrameCodec::encode($message));
    fflush($connection);
    fclose($connection);
}
