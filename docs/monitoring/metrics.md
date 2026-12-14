# Metrics reference

`GET /metrics` exposes Prometheus text format (0.0.4). It is **off** until
`RUSTDESK_METRICS_TOKEN` is set — the endpoint answers 404 in that case, so a scanner learns
nothing — and then requires `Authorization: Bearer <token>`. A wrong token gets 401.

Two properties shape everything below:

- **A scrape is free.** The endpoint reads the cache and the config; it never queries the
  database. That is deliberate: the moment an operator most wants metrics is the moment the
  database is struggling, and a metrics endpoint that adds load (or blocks) there is worse than
  none. A regression test asserts a scrape issues zero queries.
- **Labels are bounded.** Every label value comes from a fixed list, and an unexpected value is
  folded into `unknown`. No path, device id or email ever becomes a label, so the series count
  cannot grow with the fleet.

## Gauges

| Metric | Labels | Meaning |
|---|---|---|
| `rustdesk_up` | — | Always `1` when the exposition was served. Alerts on "the process is alive" should use Prometheus's own `up`, not this. |
| `rustdesk_build_info` | `version` | Always `1`; the value is the application version, so a dashboard can show what is actually deployed. |
| `rustdesk_devices_total` | — | Registered devices, **sampled** once a minute. |
| `rustdesk_devices_online` | — | Devices whose heartbeat window is open, **sampled**. Maintained by `devices:sweep-offline`. |
| `rustdesk_users_total` | — | User accounts, **sampled**. |
| `rustdesk_strategies_total` | — | Configured strategies, **sampled**. |
| `rustdesk_alarms_total` | — | Recorded alarms, **sampled**. |
| `rustdesk_address_book_peers_total` | — | Address-book peers, **sampled**. |
| `rustdesk_webhook_deliveries_failed` | — | Deliveries currently recorded as failed, **sampled**. A high-water mark, not a rate: it only falls when a delivery succeeds or history is pruned. |
| `rustdesk_scheduler_last_run_timestamp_seconds` | — | Unix time of the last successful `metrics:snapshot`. `0` means it has never run. This is how a dead cron becomes visible. |

### Why the gauges are sampled

They are `COUNT(*)` queries. Running seven of them per scrape, from every scraper, on every
dashboard refresh, is a load that grows with the fleet — exactly the deployments that cannot
afford it. So `php artisan metrics:snapshot` (scheduled every minute) takes them once and the
exposition reads the result:

- a gauge is at most one minute stale;
- if the scheduler is not running, the snapshot stops and
  `rustdesk_scheduler_last_run_timestamp_seconds` goes stale, which is what
  `RustdeskSchedulerNotRunning` alerts on;
- before the first snapshot the database gauges are **absent** rather than `0`. Reporting "0
  devices" for a server whose scheduler never ran would be a lie that hides the fault. Run
  `php artisan metrics:snapshot` once after deploying if you do not run the scheduler.

## Counters

Counters are cumulative until the cache entry is cleared. Every series is exposed from the
first scrape (value `0`), so an `increase(...) == 0` rule works before the first event.

| Metric | Labels | Meaning |
|---|---|---|
| `rustdesk_http_requests_total` | `group`, `status` | Requests answered, by surface and status class. |
| `rustdesk_login_attempts_total` | `result` | Sign-in attempts by outcome. |
| `rustdesk_client_heartbeats_total` | — | `POST /api/heartbeat` requests received. |
| `rustdesk_webhook_delivery_failures_total` | `type` | Webhook delivery attempts that failed, by format. |

### `rustdesk_http_requests_total`

- `group`: `console` (`/admin/*`), `api` (`/api/*`), `auth` (sign-in paths on either surface:
  `/admin/login`, `/admin/sso/*`, `/admin/2fa/*`, `/api/login`, `/api/oidc/*`, `/api/oauth/*`),
  `other`.
- `status`: `2xx`, `3xx`, `4xx`, `5xx`, `other`.

`/metrics`, `/healthz` and `/up` are not counted: a scrape loop is not application traffic and
must not show up in every rate on the graphs.

The count is taken from the response the client actually received — the listener runs after the
framework has rendered an error page — so an unhandled exception appears as `5xx` rather than
disappearing.

```promql
# requests per second by surface
sum by (group) (rate(rustdesk_http_requests_total[5m]))

# 5xx share of each surface
sum by (group) (rate(rustdesk_http_requests_total{status="5xx"}[5m]))
  / sum by (group) (rate(rustdesk_http_requests_total[5m]))
```

### `rustdesk_login_attempts_total`

- `result`: `success`, `failure`, `throttled`, `challenge`.

| Value | When |
|---|---|
| `success` | A session or token was issued. |
| `failure` | Credentials rejected, unknown account, disabled account, or any answer that did not sign anyone in. |
| `challenge` | The password was accepted and a second factor is pending (`/admin/2fa/*`, `type=email_check`). |
| `throttled` | The endpoint answered `429`. The client API does this; the console re-renders the form with an error instead, so a rate-limited console attempt counts as `failure`. |

Only `POST /api/login` and `POST /admin/login` are counted. Console SSO callbacks and 2FA
verification are separate steps, not credential submissions.

The client API answers failures with HTTP `200` and an `error` key (the RustDesk contract), so
the outcome is read from the body — `type` and `error` — not from the status line.

### `rustdesk_client_heartbeats_total`

Every `POST /api/heartbeat`, including one rejected because the device is unknown: a fleet that
is *trying* is different from one that is not.

```promql
# nothing has arrived for half an hour on a deployment that has devices
sum(increase(rustdesk_client_heartbeats_total[30m])) == 0
  and on () sum(rustdesk_devices_total) > 0
```

### `rustdesk_webhook_delivery_failures_total`

- `type`: `generic`, `slack`, `telegram`, `discord`, `ntfy`, `unknown`.

Counted **per attempt**, not per delivery: a destination that is down fails every retry, and
that climbing count is the signal. The retry schedule itself is unchanged — see
`WebhookDelivery::next_attempt_at`.

```promql
sum by (type) (increase(rustdesk_webhook_delivery_failures_total[30m])) > 2
```

## Scraping

```yaml
scrape_configs:
  - job_name: rustdesk-api
    metrics_path: /metrics
    authorization:
      type: Bearer
      credentials_file: /etc/prometheus/secrets/metrics_token
    static_configs:
      - targets: ['rustdesk-api:80']
```

A 15-second interval is the intended default: the counters are cheap (one cache increment per
request) and the sampled gauges move once a minute regardless of how often you scrape.

## Operational notes

- **`cache:clear` resets counters.** Prometheus reads that as a counter reset; `rate()` and
  `increase()` cope. Absolute totals are not a billing record.
- **Cache backend.** Redis is best (atomic increments, no transaction). The default `database`
  store costs one extra row update per request; the file/array stores also work. A failing cache
  never breaks a request — the write is swallowed and logged at debug level.
- **Cardinality.** Adding a label value means adding it to `MetricsCollector`'s catalogue; the
  test `tests/Feature/MetricsTest.php` renders every series and fails when the exposition and
  the catalogue disagree.
- **The rules that use these metrics** ship with matching promtool fixtures in
  `deploy/monitoring/`; see `deploy/monitoring/README.md`.
