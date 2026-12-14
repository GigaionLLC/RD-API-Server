<?php

namespace App\Support\Rendezvous;

/**
 * Parsing for the `host:port` strings RustDesk deployments configure.
 *
 * `RUSTDESK_ID_SERVER` and `RUSTDESK_RELAY_SERVER` are handed to clients verbatim, so they
 * arrive in whatever form an operator copied: `hbbs:21116`, `[fd00::5]:21116`, a bare host,
 * and occasionally with a scheme pasted in front. Both probes need the host and the port
 * separately, and both refuse anything they cannot read exactly, rather than guessing a
 * default that would probe a port nobody configured.
 */
final class Endpoint
{
    /**
     * @return array{host: string, port: int}|null
     */
    public static function parse(string $value, int $defaultPort = 0): ?array
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1) {
            $value = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $value);
            $value = rtrim($value, '/');
            // A path or query in a scheme-carrying value means it was never a host:port.
            if (str_contains($value, '/') || str_contains($value, '?')) {
                return null;
            }
        }

        $host = '';
        $port = $defaultPort;

        if (str_starts_with($value, '[')) {
            $end = strpos($value, ']');
            if ($end === false) {
                return null;
            }
            $host = substr($value, 1, $end - 1);
            $rest = substr($value, $end + 1);
            if ($rest !== '') {
                if (! str_starts_with($rest, ':')) {
                    return null;
                }
                $port = self::port(substr($rest, 1));
            }
        } else {
            $colons = substr_count($value, ':');
            if ($colons === 0) {
                $host = $value;
            } elseif ($colons === 1) {
                [$host, $rawPort] = explode(':', $value, 2);
                $port = self::port($rawPort);
            } else {
                // An unbracketed IPv6 literal can only be a host; a port would be ambiguous.
                $host = $value;
                $port = $defaultPort;
            }
        }

        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }

        return ['host' => $host, 'port' => $port];
    }

    /** `host:port`, with brackets around an IPv6 literal, as the socket layer wants it. */
    public static function format(string $host, int $port): string
    {
        return (str_contains($host, ':') ? '['.$host.']' : $host).':'.$port;
    }

    /**
     * Whether this address is the machine we are running on.
     *
     * Both probes refuse these. For the online query a loopback ID server is a development
     * convenience that no client can use; for the relay it is worse than useless — hbbr
     * treats a loopback peer as its unauthenticated command console (docs/web-client-deployment.md
     * §7), so a "successful" loopback probe would prove the port answers and nothing about
     * relaying.
     */
    public static function isLoopback(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($host === '::1') {
            return true;
        }

        // 127.0.0.0/8, including the IPv4-mapped form.
        return str_starts_with($host, '127.')
            || str_starts_with(strtolower($host), '::ffff:127.');
    }

    /**
     * Whether this address is one a socket cannot be opened against at all.
     */
    public static function isUnspecified(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), ['0.0.0.0', '::', ''], true);
    }

    private static function port(string $raw): int
    {
        return ctype_digit($raw) ? (int) $raw : 0;
    }
}
