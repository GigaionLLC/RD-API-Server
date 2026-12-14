<?php

namespace App\Support\Rendezvous;

/**
 * Opens a TCP connection for the two probes.
 *
 * Both of them need to fail rather than wait: the online query runs while a page renders and
 * the relay check runs behind a button, and either one against a host that does not answer
 * must cost a bounded timeout. That is also what makes them testable without a real hbbs or
 * hbbr — a test hands in a socket pair that already holds the recorded frames.
 */
interface Connector
{
    /**
     * @return RendezvousConnection|null null when no connection could be established
     */
    public function connect(string $host, int $port, float $timeoutSeconds): ?RendezvousConnection;
}
