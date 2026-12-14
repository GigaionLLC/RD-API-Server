<?php

namespace App\Support\Rendezvous;

/**
 * The real connector: one non-blocking TCP socket, established within a timeout.
 */
final class TcpConnector implements Connector
{
    public function connect(string $host, int $port, float $timeoutSeconds): ?RendezvousConnection
    {
        $uri = 'tcp://'.Endpoint::format($host, $port);
        $errno = 0;
        $error = '';

        $stream = @stream_socket_client(
            $uri,
            $errno,
            $error,
            max(0.05, $timeoutSeconds),
            STREAM_CLIENT_CONNECT,
        );

        if ($stream === false) {
            return null;
        }

        return RendezvousConnection::fromStream($stream, $uri);
    }
}
