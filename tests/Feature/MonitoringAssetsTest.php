<?php

namespace Tests\Feature;

use App\Services\MetricsCollector;
use App\Services\MetricsSnapshot;
use Tests\TestCase;

/**
 * The monitoring assets in `deploy/monitoring/` against the metrics this application actually
 * exposes.
 *
 * promtool proves a rule is syntactically valid and behaves as its fixtures say; it cannot know
 * that `rustdesk_device_online` (one letter missing) is a metric nobody exports, and a rule
 * built on a name that does not exist is the worst kind: it is silent, and it looks like
 * everything is fine. This test closes that gap, plus the two drift risks that come with files
 * outside the PHP suite — an alert with no fixture, and an unpinned image in the compose example.
 */
class MonitoringAssetsTest extends TestCase
{
    private const RULES = 'deploy/monitoring/prometheus/alerts.yml';

    private const FIXTURES = 'deploy/monitoring/prometheus/tests/alerts.test.yml';

    private const SCRAPE_CONFIG = 'deploy/monitoring/prometheus/prometheus.example.yml';

    private const DASHBOARD = 'deploy/monitoring/grafana/dashboard.json';

    private const COMPOSE = 'deploy/monitoring/docker-compose.monitoring.yml';

    /**
     * Metrics that come from Prometheus itself or from blackbox_exporter rather than from this
     * application, so their names are not in the catalogue below.
     *
     * @var array<int, string>
     */
    private const EXTERNAL_METRICS = [
        'up',
        'probe_success',
        'probe_http_status_code',
        'probe_duration_seconds',
        'probe_http_duration_seconds',
    ];

    public function test_every_rule_and_dashboard_metric_is_one_the_server_exposes(): void
    {
        $known = array_merge(
            array_keys(MetricsSnapshot::GAUGES),
            [
                MetricsCollector::HTTP_REQUESTS,
                MetricsCollector::LOGIN_ATTEMPTS,
                MetricsCollector::CLIENT_HEARTBEATS,
                MetricsCollector::WEBHOOK_FAILURES,
                MetricsCollector::SCHEDULER_LAST_RUN,
                MetricsCollector::BUILD_INFO,
                'rustdesk_up',
            ],
            self::EXTERNAL_METRICS,
        );

        $unknown = [];

        foreach ([self::RULES, self::FIXTURES, self::SCRAPE_CONFIG, self::DASHBOARD] as $file) {
            $contents = $this->contents($file);

            // Any `word` that starts with rustdesk_, plus the external names, anywhere in the
            // file. Comments count too: a metric named in a comment that does not exist sends
            // the next reader looking for a bug in the code.
            preg_match_all('/\b(?:rustdesk_[a-z0-9_]+|up|probe_[a-z0-9_]+)\b/', $contents, $matches);

            foreach (array_unique($matches[0]) as $name) {
                if (! in_array($name, $known, true)) {
                    $unknown[] = $file.': '.$name;
                }
            }
        }

        $this->assertSame([], $unknown, 'Monitoring assets name metrics the server does not expose.');
    }

    public function test_every_alert_has_a_promtool_fixture(): void
    {
        preg_match_all('/^\s*- alert: (\w+)$/m', $this->contents(self::RULES), $alerts);
        preg_match_all('/alertname: (\w+)/', $this->contents(self::FIXTURES), $fixtures);

        $this->assertSame(
            [],
            array_diff($alerts[1], $fixtures[1]),
            'Every alert in alerts.yml needs at least one case in tests/alerts.test.yml.',
        );

        // And the reverse: a fixture for an alert that no longer exists is dead weight that
        // promtool silently accepts.
        $this->assertSame([], array_diff($fixtures[1], $alerts[1]));
    }

    public function test_the_required_alerts_are_present(): void
    {
        // The set an operator was promised. Renaming one is a documentation change as well as
        // a code change, so pin the names.
        preg_match_all('/^\s*- alert: (\w+)$/m', $this->contents(self::RULES), $alerts);

        $this->assertSame([
            'RustdeskApiDown',
            'RustdeskDatabaseDown',
            'RustdeskLoginFailureSpike',
            'RustdeskMetricsScrapeFailing',
            'RustdeskNoClientHeartbeats',
            'RustdeskSchedulerNotRunning',
            'RustdeskServerErrorRate',
            'RustdeskWebhookFailures',
        ], $this->sorted($alerts[1]));
    }

    public function test_the_dashboard_is_valid_json_with_panels(): void
    {
        $dashboard = json_decode($this->contents(self::DASHBOARD), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('rustdesk-api-overview', $dashboard['uid']);
        $this->assertGreaterThanOrEqual(8, count($dashboard['panels']));

        foreach ($dashboard['panels'] as $panel) {
            $this->assertNotEmpty($panel['targets'], 'Panel "'.$panel['title'].'" has no query.');
            foreach ($panel['targets'] as $target) {
                $this->assertNotEmpty($target['expr'], 'Panel "'.$panel['title'].'" has an empty query.');
            }
        }
    }

    public function test_the_compose_example_pins_every_image_by_digest(): void
    {
        // Same rule as docker/README.md's pin table: a tag can be moved under your feet, a
        // digest cannot.
        preg_match_all('/^\s*image:\s*(\S+)$/m', $this->contents(self::COMPOSE), $images);

        $this->assertNotSame([], $images[1]);

        foreach ($images[1] as $image) {
            $this->assertMatchesRegularExpression(
                '#^[a-z0-9][a-z0-9._/-]*:[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$#',
                $image,
                'Every image in the monitoring compose file must be pinned by tag and digest.',
            );
        }
    }

    public function test_the_compose_example_never_ships_a_default_password(): void
    {
        $compose = $this->contents(self::COMPOSE);

        // `:?` makes compose refuse to start without a value, instead of falling back to a
        // password everybody knows.
        $this->assertStringContainsString('GF_SECURITY_ADMIN_PASSWORD: ${GRAFANA_ADMIN_PASSWORD:?', $compose);
        $this->assertStringNotContainsString('admin:admin', $compose);
    }

    /**
     * @param  array<int, string>  $values
     * @return array<int, string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private function contents(string $path): string
    {
        $full = dirname(__DIR__, 2).'/'.$path;

        $this->assertFileExists($full);

        return (string) file_get_contents($full);
    }
}
