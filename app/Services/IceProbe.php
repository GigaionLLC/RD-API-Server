<?php

namespace App\Services;

/**
 * Optional reachability check for the STUN servers in a device policy.
 *
 * A wrong STUN host is invisible until a WebRTC session fails to find a path, and the client
 * reports nothing useful when that happens. This sends one RFC 5389 binding request to each
 * configured server and reports whether an answer came back.
 *
 * Two deliberate limits keep it from becoming a request forwarder (the SSRF shape):
 *
 *  - the host list is never taken from the request. `StrategyController::probeIce()` reads the
 *    STUN entries out of the strategy's own stored `ice-servers` value, so an operator can only
 *    probe a host they already configured;
 *  - it speaks UDP to a fixed port per entry, with a short timeout and a cap on how many entries
 *    are probed per request. A host that swallows the packet costs one timeout, not a hang.
 *
 * TURN servers are not probed: an Allocate request needs the long-term credential handshake, and
 * a failed one says less than the client's own log would. The report says so instead of implying
 * the TURN entry was verified.
 */
class IceProbe
{
    /** Per-entry wait for a binding response. */
    public const TIMEOUT_SECONDS = 1;

    /** Most entries probed per request, so one click cannot open an unbounded number of sockets. */
    public const MAX_ENTRIES = 3;

    /** RFC 5389 magic cookie. */
    private const MAGIC_COOKIE = "\x21\x12\xa4\x42";

    /**
     * @param  list<array{scheme: string, host: string, port: int, url: string}>  $entries
     * @return list<array{url: string, host: string, port: int, status: string, detail: string, latency_ms: ?int}>
     */
    public function probeAll(array $entries): array
    {
        $results = [];

        foreach (array_slice($entries, 0, self::MAX_ENTRIES) as $entry) {
            $results[] = $this->probe($entry['host'], $entry['port']) + [
                'url' => $entry['url'],
                'host' => $entry['host'],
                'port' => $entry['port'],
            ];
        }

        return $results;
    }

    /**
     * @return array{status: string, detail: string, latency_ms: ?int} status: ok | unreachable | error
     */
    public function probe(string $host, int $port): array
    {
        if ($host === '' || $port < 1 || $port > 65535) {
            return ['status' => 'error', 'detail' => 'Not a usable host and port.', 'latency_ms' => null];
        }

        // Bracketed IPv6 literals are re-bracketed for the socket URI.
        $target = str_contains($host, ':') ? '['.$host.']' : $host;

        $socket = @stream_socket_client(
            'udp://'.$target.':'.$port,
            $errno,
            $errstr,
            self::TIMEOUT_SECONDS,
            STREAM_CLIENT_CONNECT,
        );

        if ($socket === false) {
            return [
                'status' => 'error',
                'detail' => 'Could not open a socket: '.($errstr !== '' ? $errstr : 'unknown error'),
                'latency_ms' => null,
            ];
        }

        $transaction = random_bytes(12);
        $request = "\x00\x01\x00\x00".self::MAGIC_COOKIE.$transaction;

        $start = microtime(true);
        fwrite($socket, $request);

        stream_set_blocking($socket, false);
        $deadline = $start + self::TIMEOUT_SECONDS;
        $response = '';

        while (microtime(true) < $deadline) {
            $read = [$socket];
            $write = null;
            $except = null;
            $remaining = max(0, (int) ceil(($deadline - microtime(true)) * 1_000_000));

            if (stream_select($read, $write, $except, 0, $remaining) === 0) {
                continue;
            }

            $chunk = fread($socket, 2048);
            if ($chunk === false || $chunk === '') {
                continue;
            }

            // A shared public STUN server can answer with a different transaction id than ours
            // when several requests are in flight; only our own answer is proof of reachability.
            if (strlen($chunk) >= 20 && substr($chunk, 8, 12) === $transaction) {
                $response = $chunk;
                break;
            }
        }

        fclose($socket);
        $latency = (int) round((microtime(true) - $start) * 1000);

        if ($response === '') {
            return [
                'status' => 'unreachable',
                'detail' => 'No binding response within '.self::TIMEOUT_SECONDS.' s.',
                'latency_ms' => $latency,
            ];
        }

        $type = unpack('n', substr($response, 0, 2))[1] ?? 0;
        if ($type !== 0x0101) {
            return [
                'status' => 'error',
                'detail' => 'The reply is not a binding success response (0x'.dechex($type).').',
                'latency_ms' => $latency,
            ];
        }

        return ['status' => 'ok', 'detail' => 'Binding response received.', 'latency_ms' => $latency];
    }
}
