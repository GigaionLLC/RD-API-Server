<?php

namespace Tests\Support;

use App\Support\Rendezvous\Connector;
use App\Support\Rendezvous\RendezvousConnection;
use RuntimeException;

/**
 * A connector that hands out in-memory socket pairs instead of opening TCP connections.
 *
 * The recorded frames go in before the client is asked anything, so the client's read finds
 * them waiting and the test needs no second thread: everything it wants to assert — the
 * bytes the client wrote, the number of connections it opened — is on the other end of the
 * pair afterwards.
 */
final class RecordedConnector implements Connector
{
    /** @var list<resource> The ends the client does not hold. */
    private array $peers = [];

    private int $opened = 0;

    /** @var list<array{host: string, port: int}> */
    private array $targets = [];

    /**
     * @param  list<string>  $responses  raw bytes written to each new connection's peer end, in order
     * @param  bool  $unreachable  when true every connect() fails, as a closed port would
     */
    public function __construct(
        private readonly array $responses = [],
        private readonly bool $unreachable = false,
        private readonly bool $closeWithoutAnswer = false,
    ) {}

    public function connect(string $host, int $port, float $timeoutSeconds): ?RendezvousConnection
    {
        $index = $this->opened;
        $this->opened++;
        $this->targets[] = ['host' => $host, 'port' => $port];

        if ($this->unreachable) {
            return null;
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('could not create a socket pair for the test');
        }

        [$client, $peer] = $pair;
        stream_set_blocking($peer, false);

        if ($this->closeWithoutAnswer) {
            fclose($peer);

            return RendezvousConnection::fromStream($client, 'memory');
        }

        $response = $this->responses[$index] ?? '';
        if ($response !== '') {
            fwrite($peer, $response);
        }

        $this->peers[] = $peer;

        return RendezvousConnection::fromStream($client, 'memory');
    }

    /** Everything the client wrote to connection $index, read from the peer end. */
    public function requestBytes(int $index = 0): string
    {
        $peer = $this->peers[$index] ?? null;

        return is_resource($peer) ? (string) stream_get_contents($peer) : '';
    }

    public function opened(): int
    {
        return $this->opened;
    }

    /** @return list<array{host: string, port: int}> */
    public function targets(): array
    {
        return $this->targets;
    }

    public function close(): void
    {
        foreach ($this->peers as $peer) {
            if (is_resource($peer)) {
                fclose($peer);
            }
        }

        $this->peers = [];
    }

    public function __destruct()
    {
        $this->close();
    }
}
