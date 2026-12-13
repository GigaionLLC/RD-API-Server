# Monitoring and operations

What a running RD-API-Server gives you when you need to know what it is doing, and how to
wire it into tools that watch it for you.

| Surface | Where | Auth |
|---|---|---|
| Prometheus metrics | `GET /metrics` | `Authorization: Bearer $RUSTDESK_METRICS_TOKEN` (404 when the token is unset) |
| Readiness probe | `GET /healthz` | none (returns only `{"status":"ok"}` or a 503) |
| Live console numbers | Devices, Dashboard and Active sessions pages | console session + the page's permission |
| Application log | System → Server logs | `settings.view` |
| Alerting + dashboards | [`deploy/monitoring/`](../../deploy/monitoring/README.md) | — |

## Turning metrics on

```bash
# 1. a token, long and random, in the application's environment
RUSTDESK_METRICS_TOKEN=$(openssl rand -hex 32)

# 2. the scheduler, every minute (see below for why)
* * * * * cd /app && php artisan schedule:run >> /dev/null 2>&1
```

Without the token the endpoint 404s — it is indistinguishable from a route that does not exist,
so scanning for it reveals nothing. With the token set, anything without the exact bearer token
gets 401.

The scheduler matters here more than it looks: `metrics:snapshot` runs every minute, and it is
what refreshes the database gauges **and** what makes `rustdesk_scheduler_last_run_timestamp_seconds`
move. If cron is not installed, the gauges stop updating and the "scheduler not running" alert
fires — which is how a missing cron entry becomes visible instead of looking like a quiet fleet.
Run `php artisan metrics:snapshot` once by hand if you want the gauges immediately after a
deploy.

## What a scrape costs

Nothing on the database. Counters are incremented where the event happens (one cache increment
per request) and the gauges are sampled by the scheduler, so `/metrics` only reads the cache.
Scrape it as often as you like; a regression test asserts it issues zero queries. The full
metric reference — names, labels, PromQL examples, and what is deliberately sampled — is in
[metrics.md](metrics.md).

## Readiness

`GET /healthz` answers `200 {"status":"ok"}` when the database answers and
`503 {"status":"error","component":"database"}` when it does not. No version, no hostname, no
exception text: it is reachable from anywhere that can reach the app, so it says a status code
and nothing else. Use it for a load balancer, a container healthcheck, or an external uptime
monitor.

```yaml
healthcheck:
  test: ["CMD", "wget", "-qO-", "http://127.0.0.1/healthz"]
  interval: 30s
  timeout: 5s
  retries: 3
```

## Live console numbers

The devices table, the four dashboard tiles and the Active sessions page refresh from their own
JSON endpoints every 15 seconds, so an operator sees a device drop offline or a session end
without reloading. The polling:

- pauses completely while the tab is hidden (an overnight background tab sends nothing) and
  refreshes immediately when you come back to it;
- backs off and shows "Reconnecting" instead of going quiet when the server is unreachable;
- stops on a lost session or a revoked permission rather than retrying a 403 forever;
- never rebuilds the devices table, so a bulk selection survives the refresh.

Each endpoint enforces the same permission as the page it feeds (`devices.view`,
`sessions.view`, `dashboard.view`) and runs the page's own query builder, so a polled row is
authorised and filtered exactly like the row it replaces.

## The log viewer

System → Server logs shows the tail of `storage/logs` with a level filter and a download. It is
behind `settings.view`, the same permission as the support report, because a log names devices
and addresses.

Credentials are masked on the way out, on the page and in the download: `Authorization` and
`Cookie` headers, bearer tokens, `password=`/`secret=`/`token=` style fields (including
`DB_PASSWORD` style environment variables), whole URL query strings, Telegram bot tokens in a
path, and long key material. Hosts, addresses and peer ids stay readable — you opened your own
log to read them. The redaction lives in `app/Support/LogSecretRedactor.php`; the masking is
tested in both directions (what must disappear, and what must not).

The file is chosen by name, resolved inside `storage/logs`, and symlinks are refused, so
`?file=` cannot read anything else on the host.

## Alerting

`deploy/monitoring/` ships Prometheus rules for the failures worth waking up for (API down,
database down, 5xx rate, sign-in failure spike, no client heartbeats, scheduler not running,
webhook failures), a promtool fixture set that proves each rule fires, and a Grafana dashboard.
Start with its [README](../../deploy/monitoring/README.md).
