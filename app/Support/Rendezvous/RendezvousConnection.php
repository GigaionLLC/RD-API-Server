<?php

namespace App\Support\Rendezvous;

/**
 * A TCP connection that speaks RustDesk frames.
 *
 * Every deadline is explicit and every read is bounded, because both users of this class run
 * inside a web request: the online query is on a page's rendering path and the relay probe is
 * behind a button. A peer that stops talking mid-frame must cost a timeout, never a hung
 * request, so the socket is non-blocking and `stream_select` owns the waiting.
 *
 * `receive()` returns a framed payload; `receiveBytes()` returns bytes as they arrived, which
 * is what the relay probe needs — once hbbr has paired two connections it copies bytes between
 * them without framing them.
 */
final class RendezvousConnection
{
    /**
     * Cap on a single frame's payload. The largest response here is a state bitmap of a few
     * hundred bytes; a frame header is 30 bits wide, so a peer could otherwise advertise a
     * gigabyte and have us allocate it.
     */
    public const MAX_FRAME_BYTES = 262144;

    private const READ_CHUNK = 8192;

    /** @var resource */
    private $stream;

    private string $buffer = '';

    private bool $closed = false;

    /**
     * @param  resource  $stream
     */
    private function __construct($stream, public readonly string $endpoint)
    {
        $this->stream = $stream;
        stream_set_blocking($this->stream, false);
    }

    /**
     * @param  resource  $stream
     */
    public static function fromStream($stream, string $endpoint = 'memory'): self
    {
        return new self($stream, $endpoint);
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * Write one framed message. False means the peer is gone or the deadline passed with the
     * bytes still unwritten.
     */
    public function send(string $payload, float $timeoutSeconds = 2.0): bool
    {
        return $this->write(FrameCodec::encode($payload), $timeoutSeconds);
    }

    /**
     * Write bytes as they are, without a frame header.
     *
     * This is what a paired relay connection carries: once hbbr has matched two sockets it
     * copies whatever arrives on one to the other, and the bytes are the session between two
     * RustDesk clients — a frame header here would be data the peer has to decode, not
     * framing the transport would strip.
     */
    public function sendBytes(string $bytes, float $timeoutSeconds = 2.0): bool
    {
        return $this->write($bytes, $timeoutSeconds);
    }

    /**
     * Exactly $length bytes, or null when they did not all arrive in time.
     *
     * A single `fread` can return half a message, so a caller comparing what came back with
     * what it sent has to ask for a length rather than whatever happened to be readable.
     */
    public function receiveExactly(int $length, float $timeoutSeconds): ?string
    {
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while (strlen($this->buffer) < $length) {
            if (! $this->fill($deadline)) {
                break;
            }
        }

        if (strlen($this->buffer) < $length) {
            return null;
        }

        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $chunk;
    }

    /**
     * The next complete frame, or null on timeout, close, or a frame larger than the cap.
     */
    public function receive(float $timeoutSeconds): ?string
    {
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while (true) {
            $frame = FrameCodec::decode($this->buffer);
            if ($frame !== null) {
                $this->buffer = substr($this->buffer, $frame[1]);

                return $frame[0];
            }

            $declared = FrameCodec::declaredLength($this->buffer);
            if ($declared !== null && $declared > self::MAX_FRAME_BYTES) {
                $this->close();

                return null;
            }

            if (! $this->fill($deadline)) {
                return null;
            }
        }
    }

    /**
     * Whatever bytes arrive within the timeout, unframed — the payload hbbr relays between two
     * paired sockets. An empty string means nothing arrived.
     */
    public function receiveBytes(float $timeoutSeconds, int $maxBytes = 4096): string
    {
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while ($this->buffer === '') {
            if (! $this->fill($deadline)) {
                return '';
            }
        }

        $chunk = substr($this->buffer, 0, $maxBytes);
        $this->buffer = substr($this->buffer, strlen($chunk));

        return $chunk;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
    }

    public function isOpen(): bool
    {
        return ! $this->closed && is_resource($this->stream);
    }

    /**
     * Read once into the buffer, waiting until the deadline. False when nothing more is coming.
     */
    private function fill(float $deadline): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return false;
        }

        if (! $this->waitFor(read: true, timeout: $remaining)) {
            return false;
        }

        $chunk = @fread($this->stream, self::READ_CHUNK);
        if ($chunk === false) {
            $this->close();

            return false;
        }

        if ($chunk === '') {
            if (feof($this->stream)) {
                $this->close();

                return false;
            }

            return true; // a spurious wake-up; the caller re-checks its deadline
        }

        $this->buffer .= $chunk;

        return true;
    }

    private function write(string $bytes, float $timeoutSeconds): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        $offset = 0;
        $length = strlen($bytes);

        while ($offset < $length) {
            $written = @fwrite($this->stream, substr($bytes, $offset, self::READ_CHUNK));

            if ($written === false) {
                $this->close();

                return false;
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0 || ! $this->waitFor(read: false, timeout: $remaining)) {
                return false;
            }
        }

        return true;
    }

    private function waitFor(bool $read, float $timeout): bool
    {
        $seconds = (int) floor($timeout);
        $micros = (int) (($timeout - $seconds) * 1_000_000);

        $readable = $read ? [$this->stream] : [];
        $writable = $read ? [] : [$this->stream];
        $except = [];

        $ready = @stream_select($readable, $writable, $except, $seconds, $micros);

        return $ready === 1;
    }
}
