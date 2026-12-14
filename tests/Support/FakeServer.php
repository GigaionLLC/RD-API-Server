<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A PHP process that listens on 127.0.0.1 and speaks a slice of the RustDesk protocol.
 *
 * The presence client and the relay probe are about a socket that answers; a stubbed
 * connector proves the parsing but not that a real connection, a real frame and a real
 * timeout behave. These servers are deliberately tiny, and they implement the byte layout
 * independently of the class under test where it matters (the online response is encoded
 * here, not by `RendezvousMessage`), so a mistake in either side shows up as a failure.
 *
 * The scripts live in tests/Support/servers and print `READY <port>` once bound.
 */
final class FakeServer
{
    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function __construct($process, array $pipes, private readonly int $port)
    {
        $this->process = $process;
        $this->pipes = $pipes;
    }

    /**
     * @param  list<string>  $arguments
     */
    public static function start(string $script, array $arguments = []): self
    {
        $path = dirname(__DIR__).'/Support/servers/'.$script;
        if (! is_file($path)) {
            throw new RuntimeException('missing test server script '.$path);
        }

        $process = proc_open(
            array_merge([PHP_BINARY, $path], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('could not start '.$script);
        }

        $line = self::readLine($pipes[1], 10.0);
        if ($line === null || ! str_starts_with($line, 'READY ')) {
            $error = self::drain($pipes[2]);
            proc_terminate($process);
            throw new RuntimeException($script.' did not start: '.trim(($line ?? '').' '.$error));
        }

        return new self($process, $pipes, (int) substr($line, 6));
    }

    public function port(): int
    {
        return $this->port;
    }

    public function host(): string
    {
        return '127.0.0.1';
    }

    /** Whatever the server wrote to stderr, for a failure message. */
    public function errors(): string
    {
        return trim(self::drain($this->pipes[2] ?? null));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
        }

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];

        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * @param  resource|null  $stream
     */
    private static function readLine($stream, float $timeoutSeconds): ?string
    {
        if (! is_resource($stream)) {
            return null;
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $buffer = '';

        while (microtime(true) < $deadline) {
            $read = [$stream];
            $write = null;
            $except = null;

            if (@stream_select($read, $write, $except, 0, 100_000) !== 1) {
                continue;
            }

            $chunk = fgets($stream);
            if ($chunk === false) {
                return $buffer === '' ? null : $buffer;
            }

            $buffer .= $chunk;
            if (str_contains($buffer, "\n")) {
                return strtok($buffer, "\n") ?: null;
            }
        }

        return $buffer === '' ? null : $buffer;
    }

    /**
     * @param  resource|null  $stream
     */
    private static function drain($stream): string
    {
        if (! is_resource($stream)) {
            return '';
        }

        stream_set_blocking($stream, false);

        return (string) stream_get_contents($stream);
    }
}
