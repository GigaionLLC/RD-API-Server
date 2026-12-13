<?php

namespace App\Services;

use App\Support\LogSecretRedactor;

/**
 * Reads the tail of the application log for the console viewer.
 *
 * Two jobs, and both are security-relevant:
 *
 * **Never leave the log directory.** The request selects a file by *name*, never by path. A
 * name has to be a plain `*.log` basename, the resolved real path has to sit inside
 * `storage/logs`, and a symlink is refused even when it resolves inside — a deployment where
 * `laravel.log` is a symlink to `/etc/passwd` must not become a file reader. Anything else is
 * "not found", with no explanation of which rule failed.
 *
 * **Read only the tail.** A log on a busy deployment is far larger than the memory available to
 * render it, and this runs while an operator waits. Reading stops once enough lines are in hand
 * or MAX_BYTES have been pulled, whichever comes first.
 *
 * Entries are grouped the way Laravel writes them — `[time] channel.LEVEL: message` followed by
 * continuation lines (a stack trace) — because a trace presented as forty unrelated lines is
 * worse than not showing it. Redaction happens per line, at the last possible moment.
 */
final class ServerLogReader
{
    public const MAX_LINES = 2000;

    /** Line counts the viewer offers. */
    public const LINE_CHOICES = [100, 200, 500, 1000, 2000];

    /** Levels Laravel writes, for the filter. */
    public const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    /** How far back to read, whatever the line count asks for. 8 MiB is tens of thousands of lines. */
    private const MAX_BYTES = 8 * 1024 * 1024;

    private const CHUNK_BYTES = 8192;

    /** `[2026-08-17 02:00:00] production.ERROR: message` */
    private const ENTRY_PATTERN = '/^\[(?<time>[^\]]+)\]\s+(?<channel>[^.\s]+)\.(?<level>[A-Za-z]+):\s?(?<message>.*)$/';

    public function __construct(private readonly LogSecretRedactor $redactor) {}

    /** The only directory this class may read. */
    public function directory(): string
    {
        $directory = storage_path('logs');
        $real = realpath($directory);

        return $real === false ? $directory : $real;
    }

    /**
     * The log files present, newest first.
     *
     * @return list<array{name: string, size: int, modified: int}>
     */
    public function files(): array
    {
        $directory = $this->directory();
        $paths = glob($directory.'/*.log') ?: [];

        $files = [];
        foreach ($paths as $path) {
            if (! is_file($path) || is_link($path)) {
                continue;
            }

            $files[] = [
                'name' => basename($path),
                'size' => (int) filesize($path),
                'modified' => (int) filemtime($path),
            ];
        }

        usort($files, static fn (array $a, array $b): int => $b['modified'] <=> $a['modified']);

        return $files;
    }

    /**
     * Resolve a requested file name to a readable path inside the log directory.
     *
     * `null` means "the newest log file" (what an operator gets when they land on the page).
     * A `false` return means the name is not acceptable and the caller must 404: traversal,
     * a nested path, a non-`.log` suffix, a symlink, a directory, or a file that does not exist.
     */
    public function resolve(?string $requested): string|false|null
    {
        if ($requested === null || $requested === '') {
            $files = $this->files();

            return $files === [] ? null : $this->directory().'/'.$files[0]['name'];
        }

        // A name, not a path. No separators, no traversal, no hidden files, `.log` only.
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.log\z/', $requested) !== 1) {
            return false;
        }

        $candidate = $this->directory().'/'.$requested;

        // Refuse a symlink outright, even one that resolves inside: it is a pointer the operator
        // may not control, and checking the target is an argument about the wrong question.
        if (is_link($candidate)) {
            return false;
        }

        $real = realpath($candidate);
        if ($real === false || ! is_file($real)) {
            return false;
        }

        // Belt and braces: whatever the filesystem said, the path must be inside the directory,
        // with the separator included so a sibling `logs-backup/` cannot match a prefix check.
        if (! str_starts_with($real, $this->directory().'/')) {
            return false;
        }

        return $real;
    }

    /**
     * The tail of a log file as entries, newest first, redacted, optionally filtered by level.
     *
     * @return list<array{time: string|null, channel: string, level: string, text: string, trace: list<string>}>
     */
    public function entries(string $path, int $lines, ?string $level = null): array
    {
        $entries = $this->group($this->tail($path, $lines));

        if ($level !== null && $level !== '') {
            $wanted = strtolower($level);
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => strtolower($entry['level']) === $wanted,
            ));
        }

        // Newest first: the reason to open a log is almost always "what just happened".
        return array_reverse($entries);
    }

    /**
     * The same entries as a plain-text file, oldest first, with a short header.
     *
     * Chronological on purpose: a downloaded log is read top-down, and whatever an operator
     * pipes it into expects that order.
     */
    public function export(string $path, int $lines, ?string $level = null): string
    {
        $entries = array_reverse($this->entries($path, $lines, $level));

        $header = [
            '# '.basename($path).' — last '.$lines.' lines'.($level !== null && $level !== '' ? ', level '.strtolower($level) : ''),
            '# Downloaded '.now()->toIso8601String().' from the RD-API-Server console log viewer.',
            '# Credentials are masked as '.LogSecretRedactor::MASK.'.',
            '',
        ];

        $body = [];
        foreach ($entries as $entry) {
            $body[] = $this->format($entry);

            foreach ($entry['trace'] as $line) {
                $body[] = $line;
            }
        }

        return implode("\n", array_merge($header, $body))."\n";
    }

    /**
     * @param  array{time: string|null, channel: string, level: string, text: string}  $entry
     */
    private function format(array $entry): string
    {
        $time = $entry['time'] ?? '';

        return '['.$time.'] '.$entry['channel'].'.'.strtoupper($entry['level']).': '.$entry['text'];
    }

    /**
     * Group raw lines into entries: a header line starts an entry, anything else continues the
     * one above it (a stack trace, a dumped payload).
     *
     * @param  list<string>  $lines
     * @return list<array{time: string|null, channel: string, level: string, text: string, trace: list<string>}>
     */
    private function group(array $lines): array
    {
        $entries = [];
        $current = null;

        foreach ($lines as $line) {
            if (preg_match(self::ENTRY_PATTERN, $line, $match) === 1) {
                if ($current !== null) {
                    $entries[] = $current;
                }

                $current = [
                    'time' => $match['time'],
                    'channel' => $match['channel'],
                    'level' => strtolower($match['level']),
                    'text' => $this->redactor->redact($match['message']),
                    'trace' => [],
                ];

                continue;
            }

            if ($current === null) {
                // The tail started inside a stack trace: keep the line rather than dropping it.
                $current = [
                    'time' => null,
                    'channel' => '',
                    'level' => 'unknown',
                    'text' => $this->redactor->redact($line),
                    'trace' => [],
                ];

                continue;
            }

            $current['trace'][] = $this->redactor->redact($line);
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * The last N lines of a file, read backwards in chunks.
     *
     * @return list<string>
     */
    private function tail(string $path, int $lines): array
    {
        $lines = max(1, min($lines, self::MAX_LINES));

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        try {
            fseek($handle, 0, SEEK_END);
            $position = (int) ftell($handle);
            $buffer = '';

            while ($position > 0
                && substr_count($buffer, "\n") <= $lines
                && strlen($buffer) < self::MAX_BYTES) {
                $read = (int) min(self::CHUNK_BYTES, $position);
                $position -= $read;
                fseek($handle, $position);
                $chunk = fread($handle, $read);
                if ($chunk === false) {
                    break;
                }
                $buffer = $chunk.$buffer;
            }
        } finally {
            fclose($handle);
        }

        // The oldest read may be a partial line: drop it unless the read reached the file start.
        if ($position > 0) {
            $cut = strpos($buffer, "\n");
            $buffer = $cut === false ? '' : substr($buffer, $cut + 1);
        }

        $all = explode("\n", rtrim($buffer, "\n"));
        $all = array_map(static fn (string $line): string => rtrim($line, "\r"), $all);

        return array_values(array_slice($all, -$lines));
    }
}
