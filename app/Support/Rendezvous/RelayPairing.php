<?php

namespace App\Support\Rendezvous;

/**
 * Proves that a relay relays.
 *
 * hbbr's port answering a TCP connection says very little: nothing in the RustDesk server
 * replies on connect, so a closed port, a firewall that accepts and drops, and a
 * healthy relay all look the same from a socket that is opened and immediately closed.
 * What a session actually needs is that hbbr accepts a `RequestRelay`, is satisfied with the
 * licence key it carries, and then passes bytes between the two sides it paired.
 *
 * All three can be checked without a real peer. hbbr pairs connections by uuid, so this
 * opens two, sends `RequestRelay` on each with the same freshly generated uuid and the
 * server's public key (what a client sends: `src/client.rs` `create_relay`), then writes a
 * random token on the first and requires those exact bytes to arrive on the second. A
 * relay that is unsecured, or secured with the same key, does it; one that is secured with a
 * different key either closes both connections or leaves them waiting, and both of those
 * are a failure here.
 *
 * The uuid is random per probe and never reused, so this cannot attach itself to a real
 * session: `check_relay_uuid` (src/common.rs) allows any alphanumeric, `-` or `_` value up
 * to 128 characters, and it is discarded with the sockets.
 */
final class RelayPairing
{
    /** Bytes exchanged as proof. Long enough that a stray echo cannot match by accident. */
    private const TOKEN_BYTES = 24;

    public function __construct(
        private readonly Connector $connector,
        private readonly float $connectTimeout = 1.0,
        private readonly float $pairTimeout = 1.5,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            connector: new TcpConnector,
            connectTimeout: (float) config('rustdesk.relay_probe.connect_timeout', 1.0),
            pairTimeout: (float) config('rustdesk.relay_probe.pair_timeout', 1.5),
        );
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    public function probe(string $host, int $port, string $licenceKey): array
    {
        $target = Endpoint::format($host, $port);
        $uuid = 'rdapi-'.bin2hex(random_bytes(16));
        $token = random_bytes(self::TOKEN_BYTES);

        $first = $this->connector->connect($host, $port, $this->connectTimeout);
        if ($first === null) {
            return $this->failure('Nothing is listening on '.$target.', or it did not accept a TCP connection.');
        }

        try {
            if (! $first->send(RendezvousMessage::requestRelay('', $uuid, $licenceKey))) {
                return $this->failure('The relay accepted the connection but not the relay request.');
            }

            $second = $this->connector->connect($host, $port, $this->connectTimeout);
            if ($second === null) {
                return $this->failure('The relay accepted one connection but refused a second one from this address. Check its connection limit and whether anything is rate-limiting '.$target.'.');
            }

            try {
                if (! $second->send(RendezvousMessage::requestRelay('', $uuid, $licenceKey))) {
                    return $this->failure('The relay accepted a second connection but not the relay request.');
                }

                if (! $first->sendBytes($token, $this->pairTimeout)) {
                    return $this->failure($this->refusalDetail($first, $second, $target));
                }

                $echo = $second->receiveExactly(strlen($token), $this->pairTimeout);
                if ($echo === null) {
                    return $this->failure($this->refusalDetail($first, $second, $target));
                }

                if (! hash_equals($token, $echo)) {
                    return $this->failure('The relay passed bytes between the two connections, but not the ones that were sent. Something other than hbbr is listening on '.$target.'.');
                }

                return [
                    'ok' => true,
                    'detail' => 'hbbr paired two connections and returned '.strlen($token).' bytes unchanged, so a relayed session works on '.$target.'.',
                ];
            } finally {
                $second->close();
            }
        } finally {
            $first->close();
        }
    }

    /**
     * Why nothing came back — the distinction that decides what an operator changes.
     *
     * A relay that closed the connection refused the request, and the licence key is the
     * reason it refuses one: hbbr is started with a key (`-k`), and a request whose key is
     * not that key is dropped. A relay that kept both open and simply did not pair them is a
     * different problem, and the hbbs that hands out relay ids is the usual one.
     */
    private function refusalDetail(RendezvousConnection $first, RendezvousConnection $second, string $target): string
    {
        if (! $first->isOpen() || ! $second->isOpen()) {
            return 'hbbr closed the connection instead of pairing it. The usual cause is a licence key that is not '
                .'the relay\'s: RUSTDESK_PUBLIC_KEY must be the same `id_ed25519.pub` hbbr was started with. A relay '
                .'started without a key refuses nothing, so this is a key mismatch, not a missing one.';
        }

        return 'The relay kept both connections open but never paired them, so no bytes crossed. Check that '
            .$target.' is hbbr and not something else listening on the relay port.';
    }

    /** @return array{ok: bool, detail: string} */
    private function failure(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail];
    }
}
