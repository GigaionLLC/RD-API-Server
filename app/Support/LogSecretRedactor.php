<?php

namespace App\Support;

use App\Services\LogRedactor;

/**
 * Removes credentials from log lines for the console's server-log viewer.
 *
 * Deliberately narrower than {@see LogRedactor}, which prepares a report for a
 * public issue tracker and therefore replaces hosts, addresses and peer ids as well. This one
 * runs on an operator's own screen, where "which device, from where" is the whole reason to
 * open the log: redacting that would make the page useless. What must not survive is
 * **credentials** — a token pasted into a URL, a password in a failed-login warning, an
 * `Authorization` header echoed by an HTTP client, a RustDesk key in a config dump.
 *
 * Order matters. Header values go first, because a header's value legitimately runs to the end
 * of the line; named values follow with a bounded value so the rest of the line survives; the
 * long-base64 rule runs last, because it cannot tell a key from a hash and should only see what
 * the earlier rules left behind.
 *
 * This is a mitigation, not a guarantee: a secret in a shape nobody anticipated still reaches
 * the screen. That is why the page is behind `settings.view` and why a log is not published.
 */
final class LogSecretRedactor
{
    public const MASK = '<redacted>';

    /**
     * Names whose value is an opaque credential that runs to the end of the line.
     */
    private const HEADER_NAMES = 'authorization|proxy-authorization|www-authenticate|cookie|set-cookie|x-api-key|x-csrf-token';

    /**
     * Names whose value is a credential but is followed by more of the line: `password=… ` in a
     * message, `"token": "…"` in a JSON body.
     */
    private const FIELD_NAMES = 'api[_-]?key|apikey|access[_-]?key|access[_-]?token|refresh[_-]?token|auth[_-]?token|bearer[_-]?token|client[_-]?secret|private[_-]?key|passphrase|password|passwd|secret|token|signature|csrf[_-]?token|session[_-]?id|salt|dsn';

    public function redact(string $line): string
    {
        $line = $this->headerValues($line);
        $line = $this->authorizationSchemes($line);
        // Before named values, while the URL is still one token: masking a parameter first
        // inserts `<redacted>`, and the angle brackets stop the URL rule from seeing the query
        // at all — which is how a signature survived the first version of this class.
        $line = $this->urlQueries($line);
        $line = $this->namedValues($line);
        $line = $this->telegramBotTokens($line);

        return $this->keyMaterial($line);
    }

    /**
     * `Authorization: Bearer …`, `Cookie: …`, `X-Api-Key: …` — the value runs to the end of the
     * line, because that is what a header is.
     */
    private function headerValues(string $line): string
    {
        return (string) preg_replace(
            '/(\b(?:'.self::HEADER_NAMES.')\b["\']?\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\r\n]+)/i',
            '$1'.self::MASK,
            $line,
        );
    }

    /** `Bearer <token>` and friends, wherever they appear. */
    private function authorizationSchemes(string $line): string
    {
        return (string) preg_replace(
            '/\b(Bearer|Basic|Token)\s+[A-Za-z0-9\-._~+\/=]{6,}/i',
            '$1 '.self::MASK,
            $line,
        );
    }

    /**
     * `password=…`, `"token": "…"`, `secret: …`, `DB_PASSWORD=…`.
     *
     * Two passes because the two shapes mean different things. An SCREAMING_SNAKE name is an
     * environment variable, and `DB_PASSWORD` has to be caught even though the word is glued to
     * a prefix; a lowercase compound like `my_token_count` is an identifier and must survive,
     * which is what the lookbehind in the second pass is for. The earlier version had only the
     * second pass, and `DB_PASSWORD` was silently published.
     */
    private function namedValues(string $line): string
    {
        // Uppercase names: DB_PASSWORD, RUSTDESK_KEY, ADMIN_PASS. Constrained to a secret-ish
        // suffix so LOG_LEVEL stays readable.
        $line = (string) preg_replace(
            '/(\b[A-Z][A-Z0-9_]*?(?:PASSWORD|PASSWD|PASSPHRASE|SECRET|TOKEN|KEY|APIKEY|SIGNATURE|PASS)["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&}\]\)]+)/',
            '$1'.self::MASK,
            $line,
        );

        // Standalone names, any case: password=, "api_key":, secret:.
        $names = self::HEADER_NAMES.'|'.self::FIELD_NAMES;

        return (string) preg_replace(
            '/(?<![\w-])(["\']?(?:'.$names.')["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&}\]\)]+)/i',
            '$1'.self::MASK,
            $line,
        );
    }

    /**
     * Query strings on absolute URLs.
     *
     * Masked whole rather than parameter by parameter: `?id=7&sign=…` is a signed URL, and the
     * signature covers every other parameter, so leaving the rest visible still leaks the shape
     * of the credential. Scheme, host and path stay, because "which endpoint was called" is the
     * useful half.
     */
    private function urlQueries(string $line): string
    {
        return (string) preg_replace(
            '#(https?://[^\s"\'<>]+?)\?[^\s"\'<>]*#i',
            '$1?'.self::MASK,
            $line,
        );
    }

    /** Telegram puts the bot token in the path: /bot<id>:<secret>/sendMessage. */
    private function telegramBotTokens(string $line): string
    {
        return (string) preg_replace('~(/bot)\d+:[A-Za-z0-9_-]+~', '$1'.self::MASK, $line);
    }

    /**
     * Long base64 runs: a RustDesk public key is 44 characters, a private key 88, and a leaked
     * JWT segment looks the same. Digit-only runs are ids and timestamps, not keys.
     */
    private function keyMaterial(string $line): string
    {
        return (string) preg_replace_callback(
            '/\b[A-Za-z0-9+\/]{40,}={0,2}\b/',
            static fn (array $match): string => ctype_digit($match[0]) ? $match[0] : self::MASK,
            $line,
        );
    }
}
