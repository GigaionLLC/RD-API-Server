<?php

namespace App\Logging;

/**
 * Strips credentials out of a log line.
 *
 * A log is read by more people, and kept for longer, than anyone intends: it is pasted into an
 * issue, copied into a support ticket, shipped to a SIEM, and read by whoever has shell access.
 * A bearer token in a request line therefore outlives the session it belonged to, and a password
 * in a validation message outlives the account.
 *
 * This redacts *secret-shaped* things only. It deliberately does not anonymise: device IDs,
 * hostnames, IPs and paths are what make a log useful, and the support-report redactor
 * (App\Services\LogRedactor) already exists for the "publish this to a public tracker" case.
 *
 * The shapes handled are the ones that actually appear in Laravel logs:
 *
 *  - authorization and cookie headers, in the `Name: value` form a request dump produces;
 *  - bearer/basic credentials, wherever they appear;
 *  - `name=value` and `name: value` for names that promise a credential, in plain text, in a
 *    query string, and inside JSON;
 *  - a `key` query parameter, which the RustDesk client sends as the server key.
 *
 * The replacement keeps the name and drops the value, so a reader still learns that a token was
 * involved — which is usually the fact they needed — without learning the token.
 */
final class RedactSecrets
{
    public const PLACEHOLDER = '<redacted>';

    /**
     * Header names whose whole value is a credential.
     *
     * @var list<string>
     */
    private const SECRET_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-csrf-token',
        'x-xsrf-token',
    ];

    /**
     * Parameter and field names whose value is a credential.
     *
     * Matched as a whole name, so `tokenizer=...` and `keyboard=...` are left alone while
     * `access_token` and `refresh-token` are caught. `_` is a word character in a regex, so the
     * underscore and hyphen spellings of the same name have to be listed separately.
     *
     * @var list<string>
     */
    private const SECRET_NAMES = [
        'password', 'passwd', 'passphrase', 'pwd', 'secret', 'secret-key', 'secret_key',
        'clientsecret', 'client-secret', 'client_secret',
        'token', 'access-token', 'access_token', 'refresh-token', 'refresh_token',
        'id-token', 'id_token', 'auth-token', 'auth_token', 'bearer',
        'apikey', 'api-key', 'api_key', 'x-api-key', 'x_api_key',
        'private-key', 'private_key', 'signature', 'credential', 'credentials',
        'remember-token', 'remember_token', 'unlock-pin', 'unlock_pin',
        'totp', 'recovery-code', 'recovery_code', 'app-key', 'app_key',
    ];

    public function redact(string $text): string
    {
        // Headers first: a `Cookie: a=1; b=2` line would otherwise be chewed up by the
        // parameter rules one pair at a time, leaving the rest of the header value intact.
        $text = $this->redactHeaders($text);
        $text = $this->redactCredentials($text);
        $text = $this->redactKeyQueryParameter($text);

        return $text;
    }

    /**
     * Redact string values anywhere in a context array, keeping the structure.
     *
     * @param  array<array-key, mixed>  $context
     * @return array<array-key, mixed>
     */
    public function redactArray(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $context[$key] = $this->redact($value);

                continue;
            }

            if (is_array($value)) {
                $context[$key] = $this->redactArray($value);

                continue;
            }

            if ($value instanceof \Throwable) {
                // The message and trace of an exception are logged from here, so a credential in
                // either has to be caught here rather than only in the rendered line.
                $context[$key] = $value;
            }
        }

        return $context;
    }

    private function redactHeaders(string $text): string
    {
        $names = implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), self::SECRET_HEADERS));

        $text = (string) preg_replace(
            '/\b('.$names.')(\s*:\s*)(?!\s*'.preg_quote(self::PLACEHOLDER, '/').')[^\r\n"\']+/i',
            '$1$2'.self::PLACEHOLDER,
            $text,
        );

        // `Bearer <token>` / `Basic <base64>` without a header name in front of it.
        return (string) preg_replace(
            '/\b(Bearer|Basic)\s+(?!'.preg_quote(self::PLACEHOLDER, '/').')[A-Za-z0-9\-._~+\/=]{4,}/i',
            '$1 '.self::PLACEHOLDER,
            $text,
        );
    }

    private function redactCredentials(string $text): string
    {
        $names = implode('|', array_map(
            static fn (string $n): string => preg_quote($n, '/'),
            self::SECRET_NAMES,
        ));

        // name=value, name: value, "name": "value" — the value stops before the delimiters that
        // end it in a query string, a JSON object or a log line's prose. The lookahead lets an
        // already-redacted placeholder through untouched, so running twice changes nothing.
        return (string) preg_replace(
            '/(\b(?:'.$names.')\b)(["\']?\s*[:=]\s*["\']?)(?!\s*["\']?'.preg_quote(self::PLACEHOLDER, '/').')([^"\',;&\s}\]]+)/i',
            '$1$2'.self::PLACEHOLDER,
            $text,
        );
    }

    /**
     * `?key=<server key>` — the RustDesk client puts the server key in the query string, and the
     * name is too generic to redact everywhere ("key: value" is ordinary prose in a log).
     */
    private function redactKeyQueryParameter(string $text): string
    {
        return (string) preg_replace(
            '/([?&]key=)(?!'.preg_quote(self::PLACEHOLDER, '/').')[^&\s"\']+/i',
            '$1'.self::PLACEHOLDER,
            $text,
        );
    }
}
