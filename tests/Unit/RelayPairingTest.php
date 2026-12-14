<?php

namespace Tests\Unit;

use App\Support\Rendezvous\RelayPairing;
use App\Support\Rendezvous\TcpConnector;
use Tests\Support\FakeServer;
use Tests\TestCase;

/**
 * The relay probe against a stand-in hbbr on a real TCP socket.
 *
 * Nothing here mocks a socket: the probe opens two connections to a process that reads a
 * framed `RequestRelay`, refuses a key it was not started with, pairs two connections by
 * uuid and then copies bytes. That is hbbr's contract, and it is what makes the check in
 * the console worth pressing — a mock would prove the probe agrees with the mock.
 */
class RelayPairingTest extends TestCase
{
    private ?FakeServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    private function relay(string $key): FakeServer
    {
        return $this->server = FakeServer::start('hbbr-relay.php', [$key]);
    }

    private function pairing(): RelayPairing
    {
        return new RelayPairing(new TcpConnector, connectTimeout: 15.0, pairTimeout: 15.0);
    }

    public function test_a_relay_that_pairs_round_trips_the_token(): void
    {
        $server = $this->relay('SERVERKEY');

        $result = $this->pairing()->probe($server->host(), $server->port(), 'SERVERKEY');

        $this->assertTrue($result['ok'], $result['detail'].' '.$server->errors());
        $this->assertStringContainsString('paired two connections', $result['detail']);
    }

    public function test_an_unsecured_relay_pairs_without_a_key(): void
    {
        $server = $this->relay('');

        $result = $this->pairing()->probe($server->host(), $server->port(), '');

        $this->assertTrue($result['ok'], $result['detail'].' '.$server->errors());
    }

    public function test_a_relay_started_with_a_different_key_refuses_the_pairing(): void
    {
        $server = $this->relay('SERVERKEY');

        $result = $this->pairing()->probe($server->host(), $server->port(), 'SOMEONE-ELSES-KEY');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('licence key', $result['detail']);
        $this->assertStringContainsString('RUSTDESK_PUBLIC_KEY', $result['detail']);
    }

    public function test_a_closed_port_is_reported_as_nothing_listening(): void
    {
        // Bind and release a port so the number is free but plausibly nobody is on it.
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $result = $this->pairing()->probe('127.0.0.1', $port, 'SERVERKEY');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Nothing is listening', $result['detail']);
    }
}
