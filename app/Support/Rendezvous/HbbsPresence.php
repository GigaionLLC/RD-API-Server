<?php

namespace App\Support\Rendezvous;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Asks the rendezvous server which peers it currently has registered.
 *
 * A client's own liveness check is `OnlineRequest`/`OnlineResponse` (hbb_common/protos/
 * rendezvous.proto, fields 23 and 24 of the `RendezvousMessage` oneof), sent to hbbs on
 * rendezvous port − 1 — 21115 for the stock 21116. The answer is one bit per requested peer,
 * most significant bit first, and nothing else: the query is answered from hbbs's in-memory
 * peer map, so it reports peers that are registered with hbbs right now, including ones that
 * have never heartbeated to this application (src/client.rs `peer_online`).
 *
 * That makes it a second opinion rather than a replacement. This deployment's heartbeat is
 * authoritative for its own devices — it knows when one was last seen and can age it out —
 * while hbbs knows whether a peer still holds a live registration, which survives a client
 * that was configured with a different API server or that has not heartbeated yet. A device
 * that either source calls online is reported online; `App\Services\DeviceOnlineStatus`
 * combines them and says which one answered.
 *
 * Everything here is bounded. The query sits on a page-render path, so it has a connect
 * timeout, a read timeout and a total budget across all chunks, after which the remaining
 * peers are simply "unknown" and the heartbeat decides. Failures are cached as failures for
 * the same short window as answers, so a rendezvous server that is down costs one timeout
 * per window instead of one per page, and it is logged once per hour rather than once per
 * page view. Nothing here throws to the caller: presence is an enhancement to a status that
 * the heartbeat already answers, so a broken hbbs must never break the device list.
 */
final class HbbsPresence
{
    /** Ports below the rendezvous port are reserved for the online query by the protocol. */
    public const DEFAULT_RENDEZVOUS_PORT = 21116;

    public const CACHE_PREFIX = 'rd:hbbs-presence:';

    private const LOG_THROTTLE_SECONDS = 3600;

    /** Defensive ceiling: one request per chunk, and a page never needs more than a few. */
    private const MAX_PEERS = 1024;

    public function __construct(
        private readonly ?string $idServer,
        private readonly bool $enabled,
        private readonly Connector $connector,
        private readonly int $ttlSeconds = 30,
        private readonly int $chunkSize = 128,
        private readonly float $connectTimeout = 0.4,
        private readonly float $readTimeout = 0.5,
        private readonly float $budgetSeconds = 1.0,
    ) {}

    /**
     * The client as this deployment is configured: off unless an operator turned it on, and
     * pointed at the ID server the clients themselves were given.
     */
    public static function fromConfig(): self
    {
        return new self(
            idServer: (string) config('rustdesk.id_server'),
            enabled: (bool) config('rustdesk.hbbs_presence.enabled', false),
            connector: new TcpConnector,
            ttlSeconds: max(1, (int) config('rustdesk.hbbs_presence.ttl_seconds', 30)),
            chunkSize: max(1, (int) config('rustdesk.hbbs_presence.chunk_size', 128)),
            connectTimeout: (float) config('rustdesk.hbbs_presence.connect_timeout', 0.4),
            readTimeout: (float) config('rustdesk.hbbs_presence.read_timeout', 0.5),
            budgetSeconds: (float) config('rustdesk.hbbs_presence.budget_seconds', 1.0),
        );
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Peer id => online, for every peer this query could answer for.
     *
     * An id missing from the result is "unknown", not "offline": the feature is off, hbbs
     * did not answer within the budget, or the answer was unusable. The caller keeps the
     * heartbeat's verdict for those.
     *
     * @param  iterable<string>  $peerIds
     * @return array<string, bool>
     */
    public function presenceFor(iterable $peerIds): array
    {
        $ids = $this->normalise($peerIds);

        if (! $this->enabled || $ids === []) {
            return [];
        }

        $deadline = microtime(true) + max(0.0, $this->budgetSeconds);
        $states = [];

        foreach (array_chunk($ids, max(1, $this->chunkSize)) as $chunk) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $answer = $this->answerFor($chunk, $deadline);
            if ($answer === null) {
                continue;
            }

            $states += $answer;
        }

        return $states;
    }

    /**
     * The answer for one chunk, from cache when a query ran within the last window.
     *
     * @param  list<string>  $chunk
     * @return array<string, bool>|null null when hbbs did not answer
     */
    private function answerFor(array $chunk, float $deadline): ?array
    {
        $key = self::CACHE_PREFIX.'chunk:'.hash('sha256', implode("\n", $chunk));

        $cached = Cache::get($key);
        if (is_array($cached) && array_key_exists('states', $cached)) {
            /** @var array<string, bool>|null $states */
            $states = $cached['states'];

            return $states;
        }

        $states = $this->query($chunk, $deadline);

        // A failure is cached too. Without it every page view pays the full timeout while
        // hbbs is unreachable; with it, the device list stays responsive and the status
        // quietly falls back to the heartbeat for the length of the window.
        Cache::put($key, ['states' => $states], $this->ttlSeconds);

        return $states;
    }

    /**
     * One OnlineRequest, one OnlineResponse.
     *
     * @param  list<string>  $chunk
     * @return array<string, bool>|null
     */
    private function query(array $chunk, float $deadline): ?array
    {
        $target = $this->target();
        if ($target === null) {
            $this->logOnce('RUSTDESK_ID_SERVER does not name a reachable host:port.');

            return null;
        }

        $remaining = $deadline - microtime(true);
        $connection = $this->connector->connect(
            $target['host'],
            $target['port'],
            min($this->connectTimeout, max(0.05, $remaining)),
        );

        if ($connection === null) {
            $this->logOnce('could not connect to '.Endpoint::format($target['host'], $target['port']).'.');

            return null;
        }

        try {
            // `OnlineRequest.id` is the querying client's own id: the client fills it with its
            // own peer id, and hbbs answers from `peers` alone. This application is not a
            // peer, so it sends none rather than inventing one that would appear in hbbs's
            // logs as a registration.
            if (! $connection->send(RendezvousMessage::onlineRequest('', $chunk))) {
                $this->logOnce('the online query could not be written to the rendezvous server.');

                return null;
            }

            // Bounded by the whole call, not by one chunk: a second chunk must not be able to
            // spend a fresh read timeout after the budget has run out.
            $readDeadline = min(microtime(true) + $this->readTimeout, $deadline);

            while (($left = $readDeadline - microtime(true)) > 0) {
                $frame = $connection->receive($left);
                if ($frame === null) {
                    break;
                }

                $bits = RendezvousMessage::onlineResponseStates($frame);
                if ($bits === null) {
                    // Anything else is not the answer we asked for. A KeyExchange first is
                    // the documented possibility, so keep listening until the deadline.
                    continue;
                }

                if (strlen($bits) < RendezvousMessage::requiredStateBytes(count($chunk))) {
                    $this->logOnce('the rendezvous server returned a bitmap shorter than the peers it was asked about.');

                    return null;
                }

                return RendezvousMessage::statesFor($chunk, $bits);
            }

            $this->logOnce($connection->isOpen()
                ? 'the rendezvous server did not answer the online query in time.'
                : 'the rendezvous server closed the online query without answering.');

            return null;
        } finally {
            $connection->close();
        }
    }

    /**
     * Where the online query lives: the rendezvous port minus one, as the client derives it
     * (`src/client.rs` `peer_online::create_online_stream`).
     *
     * @return array{host: string, port: int}|null
     */
    private function target(): ?array
    {
        $server = Endpoint::parse((string) $this->idServer, self::DEFAULT_RENDEZVOUS_PORT);
        if ($server === null) {
            return null;
        }

        $onlinePort = $server['port'] - 1;
        if ($onlinePort < 1) {
            return null;
        }

        return ['host' => $server['host'], 'port' => $onlinePort];
    }

    /**
     * Deduplicated ids, in the order given — the bitmap is positional, so the order is the
     * protocol and must survive caching.
     *
     * @param  iterable<string>  $peerIds
     * @return list<string>
     */
    private function normalise(iterable $peerIds): array
    {
        $out = [];

        foreach ($peerIds as $id) {
            $id = trim((string) $id);

            // Anchored to the shape a RustDesk peer id actually has. A row whose id is
            // something else is not something hbbs can answer for, and truncating it would
            // ask about a peer that does not exist under a key the caller cannot match.
            if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) !== 1) {
                continue;
            }

            if (! isset($out[$id])) {
                $out[$id] = $id;
            }
            if (count($out) >= self::MAX_PEERS) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * One warning per hour, whatever fails and however often: an unreachable hbbs would
     * otherwise fill the log from every device-list page view.
     */
    private function logOnce(string $reason): void
    {
        if (! Cache::add(self::CACHE_PREFIX.'logged', 1, self::LOG_THROTTLE_SECONDS)) {
            return;
        }

        Log::warning('Rendezvous presence query failed; device status falls back to heartbeat. '.$reason);
    }
}
