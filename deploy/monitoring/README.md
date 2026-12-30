# Monitoring assets

Everything here is optional tooling for running RD-API-Server under Prometheus and Grafana.
Nothing in this directory is loaded by the application: the server only has to expose its two
endpoints (`/metrics` and `/healthz`), which it already does.

```
deploy/monitoring/
├── docker-compose.monitoring.yml      Prometheus + blackbox_exporter + Grafana, pinned
├── prometheus/
│   ├── prometheus.example.yml         two scrape jobs (metrics + readiness probe)
│   ├── alerts.yml                     eight alert rules
│   └── tests/alerts.test.yml          promtool fixtures: fire and stay-quiet cases
├── blackbox/blackbox.example.yml      the http_2xx module the health probe uses
└── grafana/
    ├── dashboard.json                 one screen: scrape health, fleet, errors, sign-ins
    └── provisioning/                  datasource + dashboard provider
```

## What the server exposes

| Endpoint | Auth | Purpose |
|---|---|---|
| `GET /metrics` | `Authorization: Bearer $RUSTDESK_METRICS_TOKEN` | Prometheus text exposition. **404 when the token is unset**, 401 when it is wrong. |
| `GET /healthz` | none | `200 {"status":"ok"}` when the database answers, `503 {"status":"unavailable"}` when it does not. No version, no hostname, no exception text. |

`/healthz` exists separately from `/metrics` because a load balancer or uptime monitor cannot
hold a bearer token, and because "is the process serving?" and "can it reach the database?" are
different questions that deserve different status codes.

## Quick start

```bash
# 1. the token the application was started with (rerun these three lines to rotate it;
#    the file is owned by Prometheus uid 65534 at mode 0400, so writing needs sudo)
install -d -m 700 deploy/monitoring/secrets
printf '%s' "$RUSTDESK_METRICS_TOKEN" | sudo tee deploy/monitoring/secrets/metrics_token >/dev/null
sudo chown 65534:65534 deploy/monitoring/secrets/metrics_token && sudo chmod 400 deploy/monitoring/secrets/metrics_token

# 2. the Docker network the application runs on, and a Grafana password
export RDAPI_NETWORK="$(docker network ls --format '{{.Name}}' | grep default | head -1)"
export GRAFANA_ADMIN_PASSWORD='choose-something-long'

# 3. start the sidecar stack
docker compose -f deploy/monitoring/docker-compose.monitoring.yml up -d
```

Prometheus lands on <http://localhost:9090>, Grafana on <http://localhost:3000> with the
committed dashboard already provisioned. If your application service is not called
`rustdesk-api` on port `80`, edit the two `targets` in
`prometheus/prometheus.example.yml`.

## Alerts and what to do about them

| Alert | Severity | Means | First response |
|---|---|---|---|
| `RustdeskApiDown` | critical | The process does not answer scrapes, and `/healthz` does not say it is healthy. | Check the container/process and the reverse proxy. If `/healthz` answers, this is a scrape problem, not an outage. |
| `RustdeskMetricsScrapeFailing` | warning | The API is healthy but `/metrics` cannot be scraped. | Compare `RUSTDESK_METRICS_TOKEN` with `secrets/metrics_token`; check the proxy passes `/metrics`. Every other rule is blind until this is fixed. |
| `RustdeskDatabaseDown` | critical | `/healthz` returned 503, which the application only does when MariaDB is unreachable. | Check the database container, credentials, `DB_HOST`/`DB_PORT`, then the application log. |
| `RustdeskServerErrorRate` | warning | More than 5% of one surface's requests are 5xx while handling at least six a minute, for ten minutes. | Read the application log (console → System → Server logs), check the database and the failing route. |
| `RustdeskLoginFailureSpike` | warning | Failed sign-ins exceed successes three to one and are at least three a minute. | Check Activity → Sign-in history for accounts and source addresses; distinguish credential guessing from one broken integration. |
| `RustdeskNoClientHeartbeats` | warning | Devices are registered and no heartbeat arrived for 30 minutes. | If not a planned shutdown window, check the client API route and the proxy. |
| `RustdeskSchedulerNotRunning` | warning | `metrics:snapshot` has not run for ten minutes, so the cron entry is missing or failing. | Install `* * * * * cd /app && php artisan schedule:run`; check the scheduler log. Without it, webhook retries, audit pruning and offline sweeps stop too. |
| `RustdeskWebhookFailures` | warning | Three or more webhook delivery attempts failed in 30 minutes for one format. | Integrations → Webhooks: use **Test**, fix the destination, then resend the failed deliveries. |

Thresholds live in `prometheus/alerts.yml` with the reasoning next to each rule. Change them
there, and change `tests/alerts.test.yml` in the same commit — the fixtures pin both the fire
and the stay-quiet case, and promtool fails when an annotation no longer matches.

## Validating a change

```bash
# syntax
docker run --rm --entrypoint promtool \
  -v "$PWD/deploy/monitoring/prometheus":/p -w /p prom/prometheus:v3.17.0 check rules alerts.yml

# behaviour (every rule, fire and stay-quiet cases)
docker run --rm --entrypoint promtool \
  -v "$PWD/deploy/monitoring/prometheus":/p -w /p prom/prometheus:v3.17.0 test rules tests/alerts.test.yml

# reload a running Prometheus after editing rules
curl -X POST http://localhost:9090/-/reload
```

`tests/Feature/MonitoringAssetsTest.php` runs in the application's own suite and checks what
promtool cannot know: that every `rustdesk_*` metric named in the rules and the dashboard is
one the server actually exposes, and that every alert has a fixture.

## Notes and limits

- **Gauges are sampled, not live.** `rustdesk_devices_total` and friends are written once a
  minute by `php artisan metrics:snapshot`; they are up to one minute stale by design (see
  `docs/monitoring/metrics.md`). Counters are incremented as events happen.
- **Counters live in the cache.** `php artisan cache:clear` restarts them from zero; Prometheus
  treats that as a counter reset, which `rate()` and `increase()` handle.
- **The API-down rule expects the readiness probe.** Without blackbox_exporter the `probe_success`
  series is missing; the rule was written to fail *open* (alert) rather than silently never
  firing, but the database alert cannot fire without the probe.
- **This stack is not started by the application's compose file.** Running it is a deployment
  decision, and the application works without it.
