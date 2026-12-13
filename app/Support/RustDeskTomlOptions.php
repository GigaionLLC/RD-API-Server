<?php

namespace App\Support;

/**
 * Reads the `[options]` table of a RustDesk client config file that an administrator pasted.
 *
 * The input is untrusted: it arrives as one textarea of a POST body. Nothing here echoes a
 * character of it, and the limits are enforced before a line is read, so a paste cannot turn
 * into a rendering, memory or log problem:
 *
 *   - at most 64 KiB and 2,000 lines;
 *   - no control character other than tab, CR and LF;
 *   - a file whose top-level keys are RustDesk.toml's is refused, because that file holds the
 *     device ID, the permanent password and the key pair (docs/modernization/
 *     18-client-option-apply-routes.md §3).
 *
 * Only `[options]` is read. Keys are bare (`[A-Za-z0-9_-]+`) or quoted, values are TOML basic
 * strings (`"…"`, decoded for `\\ \" \n \t \uXXXX`) or literal strings (`'…'`); a line inside
 * `[options]` that is neither is skipped and counted as unparsed, and everything outside
 * `[options]` is ignored and never reported. A duplicate key is last-wins, as a TOML reader
 * would do it. An escape that decodes to a control character the raw text was refused for makes
 * the line unreadable too, so a value can never carry one into the page.
 *
 * `parse()` expects `problem()` to have returned null: the controller validates the text before
 * it parses it, so a rejected paste never reaches the reader.
 */
final class RustDeskTomlOptions
{
    /** 64 KiB, in bytes. */
    public const MAX_BYTES = 65536;

    public const MAX_LINES = 2000;

    /** No RustDesk config file is anywhere near this; it bounds the result, not the input. */
    public const MAX_KEYS = 2000;

    /** Shown when the pasted file is RustDesk.toml instead of one of the three option files. */
    public const SECRET_FILE_MESSAGE = 'This looks like RustDesk.toml, which contains secrets. Paste RustDesk2.toml, RustDesk_local.toml or RustDesk_default.toml instead.';

    public const TOO_LARGE_MESSAGE = 'The pasted file is larger than 64 KiB. Paste one client config file, not a log or a directory listing.';

    public const TOO_MANY_LINES_MESSAGE = 'The pasted file has more than 2,000 lines. Paste one client config file; its [options] table is far smaller.';

    public const CONTROL_CHARACTER_MESSAGE = 'The pasted text contains control characters, which a RustDesk config file never does. Copy the file as plain text and paste it again.';

    /**
     * Top-level keys that make a file RustDesk.toml: the device ID, the permanent password, the
     * salt and the key pair. Any one of them before the first table header is enough.
     *
     * @var list<string>
     */
    private const SECRET_KEYS = ['password', 'salt', 'key_pair', 'enc_id', 'id'];

    /** The name `tableName()` gives an array-of-tables header, so it never reads as `options`. */
    private const ARRAY_OF_TABLES = '[]';

    /** What a config file may not carry raw, and a decoded value may not carry either. */
    private const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /**
     * One `key = value` line of `[options]`: a bare or quoted key, `=`, and a basic or literal
     * string. Named captures are unused; the numbered groups are 1–5 in source order.
     */
    private const KEY_VALUE = '/\A\s*(?:([A-Za-z0-9_-]+)|"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\')\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\')\s*(?:#.*)?\z/';

    /**
     * Why this text may not be compared, or null when it may. The messages state the rule and
     * repeat no part of the input.
     */
    public static function problem(string $text): ?string
    {
        if (strlen($text) > self::MAX_BYTES) {
            return self::TOO_LARGE_MESSAGE;
        }
        if (self::lineCount($text) > self::MAX_LINES) {
            return self::TOO_MANY_LINES_MESSAGE;
        }
        if (preg_match(self::CONTROL_CHARACTERS, $text) === 1) {
            return self::CONTROL_CHARACTER_MESSAGE;
        }

        if (self::looksLikeSecretFile($text)) {
            return self::SECRET_FILE_MESSAGE;
        }

        return null;
    }

    /**
     * The `[options]` keys of the text, and how many lines inside that table could not be read.
     *
     * @return array{options: array<string, string>, unparsed: int}
     */
    public static function parse(string $text): array
    {
        $options = [];
        $unparsed = 0;
        $inOptions = false;

        foreach (self::lines($text) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $table = self::tableName($trimmed);
            if ($table !== null) {
                $inOptions = $table === 'options';

                continue;
            }

            if (! $inOptions) {
                continue;
            }

            $pair = self::keyValue($line);
            if ($pair === null || $pair[0] === '' || preg_match(self::CONTROL_CHARACTERS, $pair[1]) === 1) {
                // A line we cannot read, or a value that escaped a control character the raw
                // text was refused for, is skipped and counted — never shown.
                $unparsed++;

                continue;
            }

            // Last wins, but a new key beyond the cap is skipped and counted instead of kept.
            if (! array_key_exists($pair[0], $options) && count($options) >= self::MAX_KEYS) {
                $unparsed++;

                continue;
            }

            $options[$pair[0]] = $pair[1];
        }

        return ['options' => $options, 'unparsed' => $unparsed];
    }

    /**
     * Whether the text carries the top-level keys of RustDesk.toml — the device ID, the
     * permanent password, the salt or the key pair — before its first table header.
     */
    public static function looksLikeSecretFile(string $text): bool
    {
        foreach (self::lines($text) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (self::tableName($trimmed) !== null) {
                // The first table starts the body of the file; RustDesk.toml's secrets are above it.
                return false;
            }

            $key = self::topLevelKey($line);
            if ($key !== null && in_array($key, self::SECRET_KEYS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every line, with CRLF and a lone CR normalised. A trailing newline does not add a line.
     *
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        return explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    }

    private static function lineCount(string $text): int
    {
        // Trailing line endings are not a line of their own.
        return count(self::lines(rtrim($text, "\r\n")));
    }

    /**
     * The name of a `[table]` header line, or null when the line is not one. An array of tables
     * (`[[…]]`) is a header as well, but never the `[options]` table this reader wants.
     */
    private static function tableName(string $line): ?string
    {
        $line = trim((string) preg_replace('/\s#.*\z/', '', $line));
        if (preg_match('/\A\[\[\s*[^\[\]]*?\s*\]\]\z/', $line) === 1) {
            return self::ARRAY_OF_TABLES;
        }
        if (preg_match('/\A\[\s*([^\[\]]*?)\s*\]\z/', $line, $match) !== 1) {
            return null;
        }

        return self::unquoteKey($match[1]) ?? $match[1];
    }

    /**
     * The key of a top-level `key = value` line, or null when the line is not one.
     */
    private static function topLevelKey(string $line): ?string
    {
        if (preg_match('/\A\s*(?:([A-Za-z0-9_-]+)|"((?:[^"\\\\]|\\\\.)*)"|\'([^\']*)\')\s*=/', $line, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        return self::keyFrom($match);
    }

    /**
     * One `[options]` line as a key and its value, or null when it is not a readable pair.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function keyValue(string $line): ?array
    {
        if (preg_match(self::KEY_VALUE, $line, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $key = self::keyFrom($match);
        if ($key === null) {
            return null;
        }

        if ($match[4] !== null) {
            $value = self::decodeBasicString($match[4]);

            return $value === null ? null : [$key, $value];
        }

        return $match[5] === null ? null : [$key, $match[5]];
    }

    /**
     * The key of a match of `topLevelKey()` / `KEY_VALUE`: group 1 is bare, group 2 is a basic
     * string that still needs its escapes decoded, group 3 is a literal string as it stands.
     *
     * @param  array<int|string, string|null>  $match
     */
    private static function keyFrom(array $match): ?string
    {
        if (($match[1] ?? null) !== null) {
            return (string) $match[1];
        }
        if (($match[2] ?? null) !== null) {
            return self::decodeBasicString((string) $match[2]);
        }
        if (($match[3] ?? null) !== null) {
            return (string) $match[3];
        }

        return null;
    }

    /**
     * A table name without its quotes, or null when it was not a quoted name we can read.
     */
    private static function unquoteKey(string $name): ?string
    {
        if (strlen($name) < 2) {
            return null;
        }
        if ($name[0] === '"' && str_ends_with($name, '"')) {
            return self::decodeBasicString(substr($name, 1, -1));
        }
        if ($name[0] === "'" && str_ends_with($name, "'")) {
            return substr($name, 1, -1);
        }

        return null;
    }

    /**
     * A TOML basic string body: `\\`, `\"`, `\n`, `\t` and `\uXXXX` (with a surrogate pair) only.
     * Any other escape, a lone surrogate or a broken escape makes the whole line unreadable.
     */
    private static function decodeBasicString(string $raw): ?string
    {
        $decoded = '';
        $length = strlen($raw);

        for ($i = 0; $i < $length; $i++) {
            if ($raw[$i] !== '\\') {
                $decoded .= $raw[$i];

                continue;
            }

            $i++;
            if ($i >= $length) {
                return null;
            }

            switch ($raw[$i]) {
                case '\\':
                    $decoded .= '\\';
                    break;
                case '"':
                    $decoded .= '"';
                    break;
                case 'n':
                    $decoded .= "\n";
                    break;
                case 't':
                    $decoded .= "\t";
                    break;
                case 'u':
                    $codePoint = self::hexQuad($raw, $i + 1);
                    if ($codePoint === null) {
                        return null;
                    }
                    $i += 4;

                    if ($codePoint >= 0xD800 && $codePoint <= 0xDBFF) {
                        // A high surrogate is only valid as the first half of a pair.
                        if (substr($raw, $i + 1, 2) !== '\\u') {
                            return null;
                        }
                        $low = self::hexQuad($raw, $i + 3);
                        if ($low === null || $low < 0xDC00 || $low > 0xDFFF) {
                            return null;
                        }
                        $i += 6;
                        $codePoint = 0x10000 + (($codePoint - 0xD800) << 10) + ($low - 0xDC00);
                    } elseif ($codePoint >= 0xDC00 && $codePoint <= 0xDFFF) {
                        return null;
                    }

                    $decoded .= self::utf8($codePoint);
                    break;
                default:
                    return null;
            }
        }

        return $decoded;
    }

    /**
     * Four hexadecimal digits at $offset, as a number, or null when they are not there.
     */
    private static function hexQuad(string $raw, int $offset): ?int
    {
        $hex = substr($raw, $offset, 4);
        if (strlen($hex) !== 4 || preg_match('/\A[0-9A-Fa-f]{4}\z/', $hex) !== 1) {
            return null;
        }

        return (int) hexdec($hex);
    }

    private static function utf8(int $codePoint): string
    {
        if ($codePoint < 0x80) {
            return chr($codePoint);
        }
        if ($codePoint < 0x800) {
            return chr(0xC0 | ($codePoint >> 6)).chr(0x80 | ($codePoint & 0x3F));
        }
        if ($codePoint < 0x10000) {
            return chr(0xE0 | ($codePoint >> 12)).chr(0x80 | (($codePoint >> 6) & 0x3F)).chr(0x80 | ($codePoint & 0x3F));
        }

        return chr(0xF0 | ($codePoint >> 18)).chr(0x80 | (($codePoint >> 12) & 0x3F))
            .chr(0x80 | (($codePoint >> 6) & 0x3F)).chr(0x80 | ($codePoint & 0x3F));
    }
}
