#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Snapshot the RustDesk client option-key lists straight out of a RustDesk checkout.
 *
 * Usage:
 *   php scripts/rustdesk-keys-snapshot.php /path/to/rustdesk-checkout
 *
 * Output is TAB separated, one entry per line, in source order: a `#` header line with the
 * version and commit the snapshot came from, then KEYS_SETTINGS, KEYS_LOCAL_SETTINGS,
 * KEYS_DISPLAY_SETTINGS, KEYS_BUILDIN_SETTINGS (`libs/base/src/config/keys.rs`, string values
 * re-exported from `libs/hbb_common/src/config.rs`) and finally BLOCKED_CONFIG_OPTIONS
 * (`src/hbbs_http/sync.rs`, whose bare string literals are printed as written).
 *
 *   php scripts/rustdesk-keys-snapshot.php ../rustdesk \
 *     > tests/Fixtures/rustdesk/keys-<version>.tsv
 *
 * The committed fixture is what `tests/Feature/ClientOptionCatalogTest.php` compares
 * `config/client_options.php` against, so a new RustDesk release shows up as a list of keys to
 * classify instead of a silent gap. See docs/modernization/18-client-option-apply-routes.md §6.
 *
 * No framework and no network: it reads three files and prints lines, so it can be run on a
 * bare PHP CLI (>= 8.1) next to any RustDesk checkout.
 */

const KEYS_SOURCE = 'libs/base/src/config/keys.rs';
const HBB_COMMON_SOURCE = 'libs/hbb_common/src/config.rs';
const BLOCKED_SOURCE = 'src/hbbs_http/sync.rs';

/** Lists emitted in this order, and the file each one is defined in. */
const KEY_LISTS = [
    'KEYS_SETTINGS' => KEYS_SOURCE,
    'KEYS_LOCAL_SETTINGS' => KEYS_SOURCE,
    'KEYS_DISPLAY_SETTINGS' => KEYS_SOURCE,
    'KEYS_BUILDIN_SETTINGS' => KEYS_SOURCE,
    'BLOCKED_CONFIG_OPTIONS' => BLOCKED_SOURCE,
];

/**
 * A source file this script cannot work with: missing, or shaped differently than expected.
 */
final class SourceFailure extends RuntimeException {}

/**
 * @return array{header: string, lines: list<string>}
 */
function snapshot(string $checkout): array
{
    $keys = readSource($checkout, KEYS_SOURCE);
    $hbbCommon = readSource($checkout, HBB_COMMON_SOURCE);

    $constants = [];
    foreach ([KEYS_SOURCE => $keys, HBB_COMMON_SOURCE => $hbbCommon] as $file => $source) {
        foreach (parseStringConstants(stripLineComments($source)) as $name => $value) {
            if (isset($constants[$name]) && $constants[$name] !== $value) {
                throw new SourceFailure(sprintf(
                    'constant %s is defined twice with different values: "%s" in %s and "%s" in %s',
                    $name,
                    $constants[$name],
                    $file === KEYS_SOURCE ? HBB_COMMON_SOURCE : KEYS_SOURCE,
                    $value,
                    $file,
                ));
            }
            $constants[$name] = $value;
        }
    }

    $sources = [KEYS_SOURCE => $keys, HBB_COMMON_SOURCE => $hbbCommon, BLOCKED_SOURCE => readSource($checkout, BLOCKED_SOURCE)];

    $lines = [];
    foreach (KEY_LISTS as $list => $file) {
        $body = listBody(stripLineComments($sources[$file]), $list, $file);
        foreach (parseListEntries($body, $list, $file, $constants) as $key) {
            $lines[] = $list."\t".$key;
        }
    }

    return ['header' => versionHeader($checkout), 'lines' => $lines];
}

function readSource(string $checkout, string $relative): string
{
    $path = rtrim($checkout, '/').'/'.$relative;
    if (! is_file($path)) {
        throw new SourceFailure(sprintf(
            'missing %s — is this a RustDesk checkout with the libs/hbb_common submodule? (looked for %s)',
            $relative,
            $path,
        ));
    }

    $source = file_get_contents($path);
    if ($source === false) {
        throw new SourceFailure('cannot read '.$path);
    }

    return $source;
}

/**
 * Drop `//` comments, leaving string literals (and a `//` inside one) untouched.
 */
function stripLineComments(string $source): string
{
    $out = '';
    $length = strlen($source);
    $inString = false;

    for ($i = 0; $i < $length; $i++) {
        $char = $source[$i];

        if ($inString) {
            $out .= $char;
            if ($char === '\\' && $i + 1 < $length) {
                $out .= $source[++$i];
            } elseif ($char === '"') {
                $inString = false;
            }

            continue;
        }

        if ($char === '"') {
            $inString = true;
            $out .= $char;

            continue;
        }

        if ($char === '/' && $i + 1 < $length && $source[$i + 1] === '/') {
            while ($i < $length && $source[$i] !== "\n") {
                $i++;
            }
            $out .= "\n";

            continue;
        }

        $out .= $char;
    }

    return $out;
}

/**
 * `pub const OPTION_X: &str = "value";` declarations, including ones whose value sits on the
 * next line.
 *
 * @return array<string, string>
 */
function parseStringConstants(string $source): array
{
    $pattern = '/pub const\s+(OPTION_[A-Za-z0-9_]+)\s*:\s*&\s*str\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/';
    if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) === false) {
        throw new SourceFailure('cannot parse the OPTION_* constants');
    }

    $constants = [];
    foreach ($matches as $match) {
        $constants[$match[1]] = unescapeRustString($match[2]);
    }

    return $constants;
}

/**
 * The `&[ ... ]` body of one `const NAME: &[&str] = &[ ... ];`.
 */
function listBody(string $source, string $list, string $file): string
{
    $pattern = '/(?:pub )?const\s+'.preg_quote($list, '/').'\s*:\s*&\s*\[\s*&\s*str\s*\]\s*=\s*&\s*\[(.*?)\]\s*;/s';
    if (preg_match($pattern, $source, $match) !== 1) {
        throw new SourceFailure(sprintf('cannot find the %s list in %s', $list, $file));
    }

    return $match[1];
}

/**
 * Entries of a list body, in source order: string literals verbatim, `OPTION_*` names resolved.
 *
 * @param  array<string, string>  $constants
 * @return list<string>
 */
function parseListEntries(string $body, string $list, string $file, array $constants): array
{
    $pattern = '"((?:[^"\\\\]|\\\\.)*)"|(OPTION_[A-Za-z0-9_]+)';
    if (preg_match_all('/'.$pattern.'/', $body, $matches, PREG_SET_ORDER) === false) {
        throw new SourceFailure(sprintf('cannot parse the entries of %s in %s', $list, $file));
    }

    $keys = [];
    foreach ($matches as $match) {
        if (($match[1] ?? '') !== '') {
            $keys[] = unescapeRustString($match[1]);

            continue;
        }

        $name = $match[2] ?? '';
        if (! isset($constants[$name])) {
            throw new SourceFailure(sprintf(
                '%s in %s names a constant that is not defined in %s or %s',
                $name,
                $file,
                KEYS_SOURCE,
                HBB_COMMON_SOURCE,
            ));
        }

        $keys[] = $constants[$name];
    }

    return $keys;
}

function unescapeRustString(string $value): string
{
    return str_replace(['\\\\', '\\"'], ['\\', '"'], $value);
}

/**
 * `# rustdesk <git describe> <short commit>`, or `# rustdesk unknown` when git cannot answer
 * (an exported tarball, or a checkout with no tags).
 */
function versionHeader(string $checkout): string
{
    $describe = git($checkout, ['describe', '--tags', '--always']);
    $commit = git($checkout, ['rev-parse', '--short', 'HEAD']);

    if ($describe === null || $commit === null) {
        return '# rustdesk unknown';
    }

    return sprintf('# rustdesk %s %s', $describe, $commit);
}

/**
 * @param  list<string>  $arguments
 */
function git(string $checkout, array $arguments): ?string
{
    // A checkout mounted from another user ("dubious ownership") would otherwise refuse to talk,
    // and the version line would say "unknown" for a perfectly good checkout. Only the two
    // read-only commands below ever run, so trusting this one directory is safe.
    $command = array_merge(['git', '-c', 'safe.directory='.$checkout, '-C', $checkout], $arguments);
    $pipes = [];
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        return null;
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    $stdout = trim($stdout);
    if ($status !== 0 || $stdout === '') {
        return null;
    }

    return $stdout;
}

function main(array $argv): int
{
    if (count($argv) !== 2 || $argv[1] === '') {
        fwrite(STDERR, "usage: php scripts/rustdesk-keys-snapshot.php <rustdesk-checkout>\n");
        fwrite(STDERR, "the checkout needs its libs/hbb_common submodule.\n");

        return 2;
    }

    try {
        $snapshot = snapshot($argv[1]);
    } catch (SourceFailure $failure) {
        fwrite(STDERR, 'rustdesk-keys-snapshot: '.$failure->getMessage()."\n");

        return 1;
    }

    echo $snapshot['header']."\n";
    foreach ($snapshot['lines'] as $line) {
        echo $line."\n";
    }

    return 0;
}

exit(main($argv));
