<?php

/**
 * A stand-in for hbbr's relay port, for tests only.
 *
 * hbbr's contract is small: read one framed `RequestRelay` per connection, refuse a
 * connection whose `licence_key` is not the relay's key, pair two connections carrying the
 * same `uuid`, then copy bytes between them without looking at them. That is all this does,
 * which is exactly what the probe needs to be checked against.
 *
 * Bytes that arrived together with a `RequestRelay` frame are passed on rather than dropped:
 * a probe can be descheduled long enough for the frame and its token to land in one read,
 * and the leftover would sit in PHP's own stream buffer where `stream_select` never sees it.
 *
 * Usage: php hbbr-relay.php <licence-key>   (empty means an unsecured relay)
 */
require dirname(__DIR__, 3).'/vendor/autoload.php';

use App\Support\Rendezvous\FrameCodec;

/**
 * @return array<int, string> field number => length-delimited payload
 */
function fields(string $message): array
{
    $out = [];
    $offset = 0;
    $length = strlen($message);

    while ($offset < $length) {
        $tag = readVarint($message, $offset);
        if ($tag === null) {
            return $out;
        }

        $wire = $tag & 0x07;
        $number = $tag >> 3;

        if ($wire === 0) {
            if (readVarint($message, $offset) === null) {
                return $out;
            }

            continue;
        }

        if ($wire !== 2) {
            return $out;
        }

        $size = readVarint($message, $offset);
        if ($size === null || $offset + $size > $length) {
            return $out;
        }

        $out[$number] = substr($message, $offset, $size);
        $offset += $size;
    }

    return $out;
}

function readVarint(string $message, int &$offset): ?int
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

/**
 * @param  resource  $connection
 * @return array{uuid: string, key: string, rest: string}|null
 */
function readRequestRelay($connection): ?array
{
    stream_set_timeout($connection, 5);

    $buffer = '';
    $frame = null;
    while ($frame === null) {
        $chunk = fread($connection, 4096);
        if ($chunk === false || $chunk === '') {
            fwrite(STDERR, "request read returned nothing\n");

            return null;
        }

        $buffer .= $chunk;
        $frame = FrameCodec::decode($buffer);
    }

    [$message, $end] = $frame;
    $envelope = fields($message);
    if (! isset($envelope[18])) {
        fwrite(STDERR, "first message was not a RequestRelay\n");

        return null;
    }

    $request = fields($envelope[18]);

    return [
        'uuid' => $request[2] ?? '',
        'key' => $request[6] ?? '',
        'rest' => substr($buffer, $end),
    ];
}

/**
 * @param  resource  $first
 * @param  resource  $second
 */
function relay($first, $second, string $carryFirst, string $carrySecond): void
{
    stream_set_blocking($first, false);
    stream_set_blocking($second, false);

    // Whatever arrived in the same read as each request belongs to the other side.
    if ($carryFirst !== '') {
        fwrite($second, $carryFirst);
    }
    if ($carrySecond !== '') {
        fwrite($first, $carrySecond);
    }

    $idleUntil = microtime(true) + 5.0;

    while (microtime(true) < $idleUntil) {
        $moved = false;

        foreach ([[$first, $second], [$second, $first]] as [$from, $to]) {
            // Read before waiting: PHP's stream buffer can already hold bytes that
            // stream_select on the underlying descriptor cannot report.
            $data = fread($from, 8192);
            if ($data !== false && $data !== '') {
                fwrite($to, $data);
                fwrite(STDERR, 'copied '.strlen($data)."\n");
                $moved = true;
            }
        }

        if ($moved) {
            $idleUntil = microtime(true) + 5.0;

            continue;
        }

        $read = [$first, $second];
        $write = null;
        $except = null;

        if (@stream_select($read, $write, $except, 0, 200_000) === false) {
            fwrite(STDERR, "stream_select failed\n");

            return;
        }
    }
}

$key = (string) ($argv[1] ?? '');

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
    $first = @stream_socket_accept($server, 20);
    if ($first === false) {
        break;
    }

    $request = readRequestRelay($first);
    if ($request === null || ($key !== '' && $request['key'] !== $key)) {
        // What hbbr does with a request it will not honour: nothing, then close.
        fclose($first);

        continue;
    }

    $second = @stream_socket_accept($server, 20);
    if ($second === false) {
        fclose($first);
        break;
    }

    $partner = readRequestRelay($second);
    if ($partner === null || ($key !== '' && $partner['key'] !== $key) || $partner['uuid'] !== $request['uuid']) {
        fclose($first);
        fclose($second);

        continue;
    }

    relay($first, $second, $request['rest'], $partner['rest']);
    fclose($first);
    fclose($second);
}
