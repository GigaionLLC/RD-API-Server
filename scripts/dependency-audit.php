#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * `composer audit` gate with a reviewed baseline (`scripts/audit-baseline.json`).
 *
 * Usage:
 *   php scripts/dependency-audit.php             # gate for CI: exit 1 on an unreviewed advisory
 *   php scripts/dependency-audit.php --refresh   # rewrite the baseline from the current lock file
 *
 * `composer audit` fails on every advisory the committed `composer.lock` resolves, including the
 * ones already known. A dependency refresh is a whole-lock operation, so it does not belong in an
 * unrelated change, yet a gate that is red on arrival gets switched off. This script therefore
 * fails only on advisories that are not in the baseline: the known set is visible and dated
 * instead of being a `continue-on-error`.
 *
 * The baseline is not a waiver. Each entry names its package and the reason it is still present;
 * the change that updates the package deletes the entry (the script prints entries that are no
 * longer reported so they cannot quietly rot). `--refresh` accepts everything currently
 * published, which is only correct immediately after a deliberate dependency update.
 */

const BASELINE_PATH = __DIR__.'/audit-baseline.json';

/** Severity order used for the summary line; unknown severities sort last. */
const SEVERITY_ORDER = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

$refresh = in_array('--refresh', $argv, true) || in_array('-r', $argv, true);

$report = composer_audit();

/** @return array{advisories: array<string, list<array<string, mixed>>>, abandoned: array<string, string>} */
function composer_audit(): array
{
    $command = 'composer audit --format=json --no-interaction 2>/dev/null';
    $raw = shell_exec($command);

    if (! is_string($raw) || trim($raw) === '') {
        fwrite(STDERR, "dependency-audit: `{$command}` produced no output (is Composer installed?)\n");
        exit(2);
    }

    $decoded = json_decode($raw, true);

    if (! is_array($decoded)) {
        // The advisory database itself being unreachable must fail the gate rather than pass it.
        fwrite(STDERR, "dependency-audit: could not parse the `composer audit` output\n");
        exit(2);
    }

    return [
        'advisories' => is_array($decoded['advisories'] ?? null) ? $decoded['advisories'] : [],
        'abandoned' => is_array($decoded['abandoned'] ?? null) ? $decoded['abandoned'] : [],
    ];
}

/**
 * @param  array<string, list<array<string, mixed>>>  $advisories
 * @return list<array{id: string, package: string, severity: string, title: string}>
 */
function flatten(array $advisories): array
{
    $rows = [];

    foreach ($advisories as $package => $entries) {
        foreach ($entries as $entry) {
            $rows[] = [
                'id' => (string) ($entry['advisoryId'] ?? ''),
                'package' => (string) $package,
                'severity' => strtolower((string) ($entry['severity'] ?? 'unknown')),
                'title' => (string) ($entry['title'] ?? ''),
            ];
        }
    }

    usort($rows, static function (array $a, array $b): int {
        return [SEVERITY_ORDER[$a['severity']] ?? 9, $a['package'], $a['id']]
            <=> [SEVERITY_ORDER[$b['severity']] ?? 9, $b['package'], $b['id']];
    });

    return $rows;
}

/** @return array<string, array{package: string, reason: string}> */
function load_baseline(): array
{
    if (! is_file(BASELINE_PATH)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents(BASELINE_PATH), true);
    $entries = is_array($decoded['advisories'] ?? null) ? $decoded['advisories'] : [];

    return array_filter($entries, 'is_array');
}

/** @param list<array{id: string, package: string, severity: string, title: string}> $rows */
function write_baseline(array $rows): void
{
    $known = load_baseline();
    $entries = [];

    foreach ($rows as $row) {
        $entries[$row['id']] = [
            'package' => $row['package'],
            'reason' => $known[$row['id']]['reason'] ?? 'pending a dependency refresh (see AGENT.md wrap-up)',
        ];
    }

    ksort($entries);

    $document = [
        'comment' => 'Reviewed `composer audit` findings. Delete an entry with the change that updates the package.',
        // Always an object keyed by advisory id, including when there are none.
        'advisories' => (object) $entries,
    ];

    file_put_contents(
        BASELINE_PATH,
        json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );

    fwrite(STDOUT, 'dependency-audit: baseline now lists '.count($entries)." advisorie(s)\n");
}

$rows = flatten($report['advisories']);

if ($refresh) {
    write_baseline($rows);
    exit(0);
}

$baseline = load_baseline();
$unreviewed = [];
$reported = [];

foreach ($rows as $row) {
    $reported[$row['id']] = true;

    if (isset($baseline[$row['id']])) {
        fwrite(STDOUT, "known    {$row['severity']}  {$row['package']}  {$row['id']}\n");

        continue;
    }

    $unreviewed[] = $row;
    fwrite(STDERR, "NEW      {$row['severity']}  {$row['package']}  {$row['id']}  {$row['title']}\n");
}

foreach (array_keys($baseline) as $id) {
    if (! isset($reported[$id])) {
        fwrite(STDOUT, "stale    {$id} is no longer reported; remove it from scripts/audit-baseline.json\n");
    }
}

$failure = false;

if ($unreviewed !== []) {
    fwrite(STDERR, "\ndependency-audit: ".count($unreviewed).' unreviewed advisor'.(count($unreviewed) === 1 ? 'y' : 'ies').".\n");
    fwrite(STDERR, "Update the affected package. If that is a separate change, add the advisory to\n");
    fwrite(STDERR, "scripts/audit-baseline.json with the reason it is still present.\n");
    $failure = true;
}

if ($report['abandoned'] !== []) {
    foreach ($report['abandoned'] as $package => $replacement) {
        fwrite(STDERR, "abandoned {$package} (replace with: {$replacement})\n");
    }

    $failure = true;
}

if ($failure) {
    exit(1);
}

fwrite(STDOUT, 'dependency-audit: '.count($rows)." advisorie(s), all reviewed.\n");
exit(0);
