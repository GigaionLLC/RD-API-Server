<?php

namespace App\Support;

/**
 * The `ice-servers` strategy value: a comma-separated list of STUN/TURN URLs.
 *
 * The format is not ours to choose — the RustDesk client parses it itself
 * (`libs/hbb_common/src/webrtc.rs`, `parse_ice_servers` / `get_ice_server_from_url`), and its
 * parser is strict in a way that is worth enforcing here rather than discovering in the field:
 *
 *  - only `stun:`, `stuns:`, `turn:` and `turns:` schemes are read; anything else is dropped
 *    silently;
 *  - TURN entries must carry credentials in the `turn://user:pass@host:port` form. The RFC 7065
 *    `turn:host:port` spelling has nowhere to put them, and the client drops a credential-less
 *    TURN server — but not before `new_peer_connection` has rejected every configured server,
 *    which fails *all* peer connections, including plain non-relay ones;
 *  - a port that is present must parse; the client refuses the whole entry otherwise;
 *  - an IPv6 literal must be bracketed (`stun:[2001:db8::1]:3478`), because `2001:db8::1:3478`
 *    cannot be split unambiguously and the client's parser gives up on it;
 *  - when the list carries no STUN entry at all, the client prepends its own defaults, so a
 *    TURN-only list is legal but worth a warning;
 *  - the whole value travels as one `config_options` string, so it has to stay short.
 *
 * Validation returns messages, never the value: the value can contain a TURN password, and an
 * error is rendered in the browser and may be logged.
 */
final class IceServers
{
    /** Longest accepted list. Eight entries is more than any WebRTC deployment needs. */
    public const MAX_LENGTH = 500;

    public const MAX_ENTRIES = 8;

    /** Accepted schemes, in the order the client checks them. */
    public const SCHEMES = ['stun', 'stuns', 'turn', 'turns'];

    /**
     * Presets offered by the device-policy editor. `default` leaves the key unset (the client
     * then uses its four built-in STUN servers), `public-stun` pins the two most common public
     * ones, and `custom-turn` is not a value at all — it only switches the control's guidance.
     */
    public const PRESET_DEFAULT = 'default';

    public const PRESET_PUBLIC_STUN = 'public-stun';

    public const PRESET_CUSTOM_TURN = 'custom-turn';

    /** The public STUN servers the client itself ships with, as an explicit list. */
    public const PUBLIC_STUN = 'stun:stun.cloudflare.com:3478,stun:stun.l.google.com:19302';

    /**
     * Parse the value into entries. Invalid entries are reported in `errors` and skipped.
     *
     * @return array{
     *     entries: list<array{scheme: string, host: string, port: int, url: string}>,
     *     errors: list<string>,
     *     warnings: list<string>
     * }
     */
    public static function parse(string $value): array
    {
        $value = trim($value);
        $result = ['entries' => [], 'errors' => [], 'warnings' => []];

        if ($value === '') {
            return $result;
        }

        if (strlen($value) > self::MAX_LENGTH) {
            $result['errors'][] = 'The ICE server list is longer than '.self::MAX_LENGTH.' characters.';

            return $result;
        }

        $raw = array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $e): bool => $e !== ''));

        if (count($raw) > self::MAX_ENTRIES) {
            $result['errors'][] = 'At most '.self::MAX_ENTRIES.' ICE servers can be listed.';

            return $result;
        }

        $hasStun = false;
        $hasTurn = false;

        foreach ($raw as $index => $url) {
            $number = $index + 1;
            $parsed = self::parseUrl($url);

            if (is_string($parsed)) {
                $result['errors'][] = 'Entry '.$number.': '.$parsed;

                continue;
            }

            if (in_array($parsed['scheme'], ['turn', 'turns'], true)) {
                $hasTurn = true;
            } else {
                $hasStun = true;
            }

            $result['entries'][] = $parsed;
        }

        if ($hasTurn && ! $hasStun) {
            $result['warnings'][] = 'No STUN server is listed, so the client adds its own four public STUN servers alongside these TURN entries.';
        }

        return $result;
    }

    /**
     * Whether every entry is valid (empty is valid: the client keeps its defaults).
     */
    public static function isValid(string $value): bool
    {
        return self::parse($value)['errors'] === [];
    }

    /**
     * The value a preset stands for, or null when the preset is not a fixed list
     * (`custom-turn` only changes the editor's guidance).
     */
    public static function presetValue(string $preset): ?string
    {
        return match ($preset) {
            self::PRESET_DEFAULT => '',
            self::PRESET_PUBLIC_STUN => self::PUBLIC_STUN,
            default => null,
        };
    }

    /**
     * The hosts a value names, for the optional reachability probe. Only hosts the administrator
     * already stored, which is what keeps the probe from becoming a request forwarder.
     *
     * @return list<array{scheme: string, host: string, port: int, url: string}>
     */
    public static function stunEntries(string $value): array
    {
        return array_values(array_filter(
            self::parse($value)['entries'],
            static fn (array $entry): bool => in_array($entry['scheme'], ['stun', 'stuns'], true),
        ));
    }

    /**
     * @return array{scheme: string, host: string, port: int, url: string}|string An entry, or the
     *                                                                            reason it is invalid.
     */
    private static function parseUrl(string $url): array|string
    {
        if (str_contains($url, ' ') || str_contains($url, "\t")) {
            return 'an ICE server URL cannot contain whitespace.';
        }

        // [scheme]://[userinfo@]host[:port][?transport=udp|tcp]
        if (preg_match('~\A([a-z]+):(?://)?(?:([^@/]*)@)?(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._\-]+)(?::(\d{1,5}))?(?:\?transport=(udp|tcp))?\z~i', $url, $m) !== 1) {
            // An unbracketed IPv6 literal is the one malformed shape worth naming: `2001:db8::1`
            // cannot be split from its port, and the client refuses the whole entry.
            $afterScheme = (string) preg_replace('~\A[a-z]+:(?://)?~i', '', $url);
            $hostPart = (string) preg_split('~[/?#]~', $afterScheme)[0];
            if (substr_count($hostPart, ':') > 1) {
                return 'an IPv6 address must be bracketed, for example stun:[2001:db8::1]:3478.';
            }

            return 'expected scheme:host[:port], for example stun:stun.example.com:3478.';
        }

        $scheme = strtolower($m[1]);
        if (! in_array($scheme, self::SCHEMES, true)) {
            return 'only '.implode(', ', self::SCHEMES).' URLs are read by the client.';
        }

        // Group 2 is filled with '' by preg_match when the optional userinfo is absent, because
        // a later group on the same pattern does match.
        $userinfo = $m[2];
        $host = $m[3];
        $port = ($m[4] ?? '') !== '' ? (int) $m[4] : 3478;

        if ($port < 1 || $port > 65535) {
            return 'the port must be between 1 and 65535.';
        }

        if (str_contains($host, ':')) {
            if (! str_starts_with($host, '[')) {
                return 'an IPv6 address must be bracketed, for example stun:[2001:db8::1]:3478.';
            }
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return 'the bracketed address is not a valid IPv6 address.';
            }
        }

        if (in_array($scheme, ['turn', 'turns'], true)) {
            if ($userinfo === '') {
                return 'a TURN server needs credentials as turn://user:pass@host:port — '
                    .'the client drops a TURN entry without them, which fails every peer connection.';
            }
            [$username, $credential] = array_pad(explode(':', $userinfo, 2), 2, '');
            if (trim($username) === '' || $credential === '') {
                return 'the TURN credentials must be user:pass.';
            }
        } elseif ($userinfo !== '') {
            return 'a STUN server does not take credentials.';
        }

        return [
            'scheme' => $scheme,
            'host' => trim($host, '[]'),
            'port' => $port,
            'url' => $url,
        ];
    }
}
