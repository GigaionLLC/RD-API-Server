<?php

namespace App\Services;

use App\Support\Rendezvous\Endpoint;
use App\Support\Rendezvous\RelayPairing;

/**
 * The end-to-end relay check behind the diagnostics button.
 *
 * The diagnostics page already opens a TCP connection to each configured upstream, which
 * answers the easy half of the question. It cannot answer the hard one: hbbr says nothing on
 * connect, so a port that accepts a connection is not a relay that will carry a session —
 * a wrong licence key, a proxy in between, or something else entirely listening on 21117 all
 * pass that check. `App\Support\Rendezvous\RelayPairing` pairs two connections the way a
 * session does and proves bytes cross; this class decides whether probing is allowed at all,
 * what to probe, and how to say the result to an operator.
 *
 * The target is taken from configuration and from nowhere else. There is no request
 * parameter for it, so this cannot be aimed at an arbitrary host: an admin-only button that
 * opened a TCP connection to whatever it was told would be a server-side request forgery
 * primitive reachable from a browser session.
 */
final class RelayProbeService
{
    public const OK = 'ok';

    public const FAIL = 'fail';

    public const DEFAULT_PORT = 21117;

    public function __construct(
        private readonly ServerKeyService $keys,
        private readonly RelayPairing $pairing,
    ) {}

    /**
     * @return array{status: string, target: string, detail: string, ms: int}
     */
    public function probe(): array
    {
        $raw = trim((string) config('rustdesk.relay_server'));
        $endpoint = Endpoint::parse($raw, self::DEFAULT_PORT);

        if ($endpoint === null) {
            return $this->result(self::FAIL, $raw,
                'RUSTDESK_RELAY_SERVER does not name a host and port. Set it to the address clients are given, '
                .'for example `relay.example.com:21117`.', 0);
        }

        $target = Endpoint::format($endpoint['host'], $endpoint['port']);

        // An unspecified address is not a host: connecting to 0.0.0.0 reaches this machine
        // on Linux, which would turn a placeholder into a probe of localhost.
        if (Endpoint::isUnspecified($endpoint['host'])) {
            return $this->result(self::FAIL, $target,
                'RUSTDESK_RELAY_SERVER is a wildcard address, not a host. Give the relay\'s name or address as '
                .'clients see it.', 0);
        }

        // Refused rather than probed, and not because the probe would fail: a non-WebSocket
        // loopback TCP connection is how hbbs and hbbr expose their unauthenticated command
        // console, and nothing here should be in the habit of making one. A deployment whose
        // relay really is on this machine can say so explicitly.
        if (Endpoint::isLoopback($endpoint['host']) && ! (bool) config('rustdesk.relay_probe.allow_loopback', false)) {
            return $this->result(self::FAIL, $target,
                'The configured relay is a loopback address, so this check refuses to touch it: hbbs and hbbr treat '
                .'a non-WebSocket loopback connection as their unauthenticated admin console. Point '
                .'RUSTDESK_RELAY_SERVER at the relay\'s name, or set RUSTDESK_RELAY_PROBE_ALLOW_LOOPBACK=true on a '
                .'single-host install.', 0);
        }

        $key = $this->keys->publicKey();
        $started = microtime(true);
        $outcome = $this->pairing->probe($endpoint['host'], $endpoint['port'], $key);
        $ms = (int) round((microtime(true) - $started) * 1000);

        if ($outcome['ok']) {
            return $this->result(self::OK, $target, $outcome['detail'], $ms);
        }

        // With no key configured the request carried none, so blaming a key mismatch —
        // which is what a closed connection usually means — would point at the wrong fix.
        if ($key === '') {
            return $this->result(self::FAIL, $target,
                'No server key is configured, so the relay request carried none and a relay started with `-k` '
                .'refuses it. Set RUSTDESK_PUBLIC_KEY to the `id_ed25519.pub` that hbbr uses, then check again.', $ms);
        }

        return $this->result(self::FAIL, $target, $outcome['detail'], $ms);
    }

    /**
     * @return array{status: string, target: string, detail: string, ms: int}
     */
    private function result(string $status, string $target, string $detail, int $ms): array
    {
        return ['status' => $status, 'target' => $target, 'detail' => $detail, 'ms' => $ms];
    }
}
