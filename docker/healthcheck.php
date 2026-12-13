<?php

/**
 * Container health probe for the production image (`HEALTHCHECK` in docker/Dockerfile.runtime).
 *
 * It asks the application itself, over the same Nginx/PHP-FPM path a real request takes:
 * `GET /healthz` pings the database and answers `200 {"status":"ok"}` or `503`. Anything else —
 * a stale 503, an Nginx error page, a refused connection, or no answer before the deadline —
 * exits 1 so Docker reports the container unhealthy.
 *
 * Deliberately independent of the application's autoloader and configuration: a broken bootstrap
 * is exactly the state the probe has to detect, so the probe cannot depend on it. Only PHP's HTTP
 * stream wrapper is used, keeping the runtime image free of curl.
 */
$url = getenv('HEALTHCHECK_URL') ?: 'http://127.0.0.1/healthz';

// Well below Docker's `--timeout`, so a hung database is reported as a failed probe rather than
// as a killed check process.
$timeout = (float) (getenv('HEALTHCHECK_TIMEOUT') ?: 3);

$context = stream_context_create([
    'http' => [
        'method' => 'GET',
        'timeout' => $timeout,
        'ignore_errors' => true,
        'header' => "User-Agent: rustdesk-api-healthcheck\r\n",
    ],
]);

$body = @file_get_contents($url, false, $context);

if ($body === false) {
    fwrite(STDERR, "healthcheck: {$url} could not be reached\n");
    exit(1);
}

// The last status line wins, so a redirect chain that ends in an error is still an error.
$status = 0;
foreach ($http_response_header ?? [] as $line) {
    if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#', (string) $line, $matches) === 1) {
        $status = (int) $matches[1];
    }
}

$payload = json_decode($body, true);

if ($status !== 200 || ! is_array($payload) || ($payload['status'] ?? null) !== 'ok') {
    fwrite(STDERR, "healthcheck: {$url} answered HTTP {$status}\n");
    exit(1);
}

exit(0);
