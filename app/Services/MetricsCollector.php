<?php

namespace App\Services;

use App\Models\Webhook;
use App\Support\HttpMetrics;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Counters for the Prometheus exposition, plus the text format around every metric.
 *
 * A counter is a single cache entry that is atomically incremented where the event happens
 * (once per request, once per failed webhook delivery), so `/metrics` only reads values: no
 * COUNT queries, no table scans, no writes. The cache is the default store the application
 * already uses for rate limiting and the device sweep, so this needs no new infrastructure —
 * Redis when configured, the `cache` table otherwise.
 *
 * Two rules keep it survivable:
 *
 *  - **Bounded labels only.** Every label value comes from a fixed list below. An unknown
 *    value is folded into `unknown` instead of creating a new series, because a counter
 *    labelled with arbitrary input is how a metrics endpoint becomes the outage.
 *  - **Never break the request.** A failing cache (database down, Redis down) is logged at
 *    debug level and swallowed. Metrics are diagnostic; they must not be able to turn an
 *    error into a larger error.
 *
 * Counters are cumulative for the life of the cache entry and are never reset by expiry:
 * `Cache::increment()` with no TTL creates the key permanently. A deployment that clears the
 * cache restarts them from zero, which `rate()` and `increase()` handle as a counter reset.
 */
final class MetricsCollector
{
    public const HTTP_REQUESTS = 'rustdesk_http_requests_total';

    public const LOGIN_ATTEMPTS = 'rustdesk_login_attempts_total';

    public const CLIENT_HEARTBEATS = 'rustdesk_client_heartbeats_total';

    public const WEBHOOK_FAILURES = 'rustdesk_webhook_delivery_failures_total';

    public const SCHEDULER_LAST_RUN = 'rustdesk_scheduler_last_run_timestamp_seconds';

    public const BUILD_INFO = 'rustdesk_build_info';

    /** Prefix for every cache key this class owns. */
    private const KEY_PREFIX = 'rd:metrics:counter:';

    /** Label value used when a caller passes one outside the fixed list. */
    private const UNKNOWN = 'unknown';

    /**
     * The counter catalogue: every series is rendered on every scrape, including the ones
     * still at zero.
     *
     * Rendering the whole catalogue (rather than only counters that have been incremented)
     * means a series exists before its first event. A dashboard query against a brand-new
     * deployment returns 0 instead of nothing, and an alert on
     * `increase(rustdesk_client_heartbeats_total[30m]) == 0` can fire, which is exactly the
     * case it exists for: a fleet that went quiet.
     *
     * @var array<string, array{help: string, labels: array<string, array<int, string>>}>
     */
    private const COUNTERS = [
        self::HTTP_REQUESTS => [
            'help' => 'HTTP requests by application surface and response status class',
            'labels' => [
                'group' => HttpMetrics::GROUPS,
                'status' => HttpMetrics::STATUSES,
            ],
        ],
        self::LOGIN_ATTEMPTS => [
            'help' => 'Sign-in attempts by outcome (POST /api/login and POST /admin/login)',
            'labels' => [
                'result' => HttpMetrics::RESULTS,
            ],
        ],
        self::CLIENT_HEARTBEATS => [
            'help' => 'Heartbeat requests received from RustDesk clients (POST /api/heartbeat)',
            'labels' => [],
        ],
        self::WEBHOOK_FAILURES => [
            'help' => 'Webhook deliveries that ended in failure, by format',
            'labels' => [
                // Listed from the model's constants (not array_keys()) because a class
                // constant expression cannot call a function; a format added to Webhook::TYPES
                // has to be added here too, or its failures fold into `unknown`.
                'type' => [
                    Webhook::TYPE_GENERIC,
                    Webhook::TYPE_SLACK,
                    Webhook::TYPE_TELEGRAM,
                    Webhook::TYPE_DISCORD,
                    Webhook::TYPE_NTFY,
                ],
            ],
        ],
    ];

    public function __construct(private readonly MetricsSnapshot $snapshot) {}

    /**
     * Add to a counter. Cheap by design: one atomic cache increment per call.
     *
     * @param  array<string, string>  $labels
     */
    public function increment(string $metric, array $labels = [], int $amount = 1): void
    {
        if ($amount === 0) {
            return;
        }

        try {
            $key = self::cacheKey($metric, $this->normalizeLabels($metric, $labels));

            // Stores that can add to a missing key (Redis, file, array) answer here; the
            // database store returns false until the row exists.
            if (Cache::increment($key, $amount) === false) {
                // `add` never overwrites, so a worker that seeded the key first is not reset
                // and the two increments still add up.
                Cache::add($key, 0);
                Cache::increment($key, $amount);
            }
        } catch (Throwable $e) {
            Log::debug('Metrics counter could not be incremented', [
                'metric' => $metric,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Read a counter back (tests and diagnostics). */
    public function counter(string $metric, array $labels = []): int
    {
        $cached = Cache::get(self::cacheKey($metric, $this->normalizeLabels($metric, $labels)));

        return is_numeric($cached) ? (int) $cached : 0;
    }

    /**
     * The Prometheus text exposition (format version 0.0.4).
     *
     * Reads the cache and the config only — no database access at all.
     */
    public function exposition(): string
    {
        $lines = [];

        $lines[] = '# HELP rustdesk_up Whether the API is responding';
        $lines[] = '# TYPE rustdesk_up gauge';
        $lines[] = 'rustdesk_up 1';

        $version = (string) config('app.version', 'unknown');
        $lines[] = '# HELP '.self::BUILD_INFO.' Build information; the value is always 1 and the version is the label';
        $lines[] = '# TYPE '.self::BUILD_INFO.' gauge';
        $lines[] = self::BUILD_INFO.'{version="'.self::escapeLabel($version).'"} 1';

        $sampled = $this->snapshot->values();
        if ($sampled !== null) {
            foreach (MetricsSnapshot::GAUGES as $name => $help) {
                if (! isset($sampled[$name])) {
                    continue;
                }

                $lines[] = "# HELP {$name} {$help} (sampled by metrics:snapshot)";
                $lines[] = "# TYPE {$name} gauge";
                $lines[] = "{$name} {$sampled[$name]}";
            }
        }

        // Always present, 0 until the scheduler has run once: "0" is the honest answer for
        // "never" and it is what makes a missing cron visible instead of absent.
        $lines[] = '# HELP '.self::SCHEDULER_LAST_RUN.' Unix time of the last successful scheduled metrics snapshot';
        $lines[] = '# TYPE '.self::SCHEDULER_LAST_RUN.' gauge';
        $lines[] = self::SCHEDULER_LAST_RUN.' '.$this->snapshot->lastRunTimestamp();

        foreach (self::COUNTERS as $name => $meta) {
            $lines[] = "# HELP {$name} {$meta['help']}";
            $lines[] = "# TYPE {$name} counter";

            foreach ($this->series($meta['labels']) as $labels) {
                $value = $this->counter($name, $labels);
                $lines[] = $name.self::formatLabels($labels).' '.$value;
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Every label combination in the catalogue, in declaration order so the output is stable
     * between scrapes (readable diffs, and no churn in a test).
     *
     * @param  array<string, array<int, string>>  $labelValues
     * @return array<int, array<string, string>>
     */
    private function series(array $labelValues): array
    {
        $combinations = [[]];

        foreach ($labelValues as $label => $values) {
            $expanded = [];
            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $expanded[] = $combination + [$label => $value];
                }
            }
            $combinations = $expanded;
        }

        return $combinations;
    }

    /**
     * Fold label values outside the catalogue into `unknown`.
     *
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    private function normalizeLabels(string $metric, array $labels): array
    {
        $known = self::COUNTERS[$metric]['labels'] ?? [];

        $normalized = [];
        foreach ($known as $label => $values) {
            $value = isset($labels[$label]) ? (string) $labels[$label] : self::UNKNOWN;
            $normalized[$label] = in_array($value, $values, true) ? $value : self::UNKNOWN;
        }

        return $normalized;
    }

    /**
     * A cache key that cannot collide between label combinations.
     *
     * Label values are already restricted to `[a-z0-9_]` by the catalogue, so `,` and `=` are
     * unambiguous separators.
     *
     * @param  array<string, string>  $labels
     */
    private static function cacheKey(string $metric, array $labels): string
    {
        $parts = [];
        foreach ($labels as $label => $value) {
            $parts[] = $label.'='.$value;
        }

        return self::KEY_PREFIX.$metric.($parts === [] ? '' : ':'.implode(',', $parts));
    }

    /**
     * @param  array<string, string>  $labels
     */
    private static function formatLabels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $parts = [];
        foreach ($labels as $label => $value) {
            $parts[] = $label.'="'.self::escapeLabel($value).'"';
        }

        return '{'.implode(',', $parts).'}';
    }

    private static function escapeLabel(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }
}
