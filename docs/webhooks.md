# Outbound webhooks

The console (**Webhooks**) sends server events (`alarm.raised`, `connection.new`,
`connection.closed`, `device.new`, …) to Slack, Telegram, or a **generic JSON** endpoint.

## Generic JSON envelope

```json
{ "event": "alarm.raised", "summary": "…", "timestamp": "2026-12-13T10:00:00+00:00", "data": { … } }
```

Headers on every generic delivery:

| Header | Meaning |
|---|---|
| `X-RustDesk-Event` | The event name. |
| `X-RD-Timestamp` | Unix time (seconds) the delivery was signed. Only when a secret is set. |
| `X-RD-Signature` | `sha256=<hex>` — HMAC-SHA256 of `"<X-RD-Timestamp>.<raw body>"` with the webhook secret. Only when a secret is set. |
| `X-RustDesk-Signature` | **Deprecated.** `sha256=<hex>` — HMAC-SHA256 of the raw body only. Kept for this release so existing receivers keep working; it will be removed in a later release. It does not protect against replay. |

Destinations are restricted to HTTP(S) on the allowed public ports (`RUSTDESK_WEBHOOK_ALLOWED_PORTS`,
default `80,443`), resolved and validated on every attempt, pinned to a public address, and never
followed across redirects. Failed deliveries are retried with exponential backoff.

## Verifying a delivery (receiver side)

1. Read the **raw** request body (before any JSON parsing / re-encoding).
2. Reject the request if `X-RD-Timestamp` is missing, not an integer, or more than **5 minutes**
   away from your clock (`abs(now - ts) > 300`). This stops an attacker who captured one delivery
   from replaying it later.
3. Compute `sha256=` + hex HMAC-SHA256 of `ts + "." + rawBody` with the shared secret.
4. Compare with `X-RD-Signature` using a **constant-time** comparison (`hash_equals`,
   `hmac.compare_digest`, `crypto.timingSafeEqual`). Never use `==`.
5. Optionally remember recently seen signatures for 5 minutes to drop exact duplicates
   (a retry is a fresh delivery with a new timestamp and signature).

PHP:

```php
$raw = file_get_contents('php://input');
$ts  = $_SERVER['HTTP_X_RD_TIMESTAMP'] ?? '';
$sig = $_SERVER['HTTP_X_RD_SIGNATURE'] ?? '';

if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
    http_response_code(401); exit;
}
$expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$raw, getenv('WEBHOOK_SECRET'));
if (! hash_equals($expected, $sig)) {
    http_response_code(401); exit;
}
```

Python:

```python
import hmac, hashlib, time

def verify(raw: bytes, ts: str, sig: str, secret: bytes) -> bool:
    if not ts.isdigit() or abs(time.time() - int(ts)) > 300:
        return False
    mac = hmac.new(secret, ts.encode() + b"." + raw, hashlib.sha256).hexdigest()
    return hmac.compare_digest("sha256=" + mac, sig)
```

### Migrating from `X-RustDesk-Signature`

Old receivers verified `HMAC(secret, rawBody)` from `X-RustDesk-Signature`. Switch to the
`X-RD-Signature` + `X-RD-Timestamp` check above; both headers are sent during the deprecation
window, so you can deploy the new check before upgrading anything else.
