<?php

namespace App\Http\Controllers;

use App\Services\MetricsCollector;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Prometheus metrics exposition (GET /metrics). Disabled (404) until RUSTDESK_METRICS_TOKEN is
 * set; once set, scrapers must present it as `Authorization: Bearer <token>`.
 *
 * The response is assembled entirely from the cache: application counters increment where the
 * event happens, and the database gauges are sampled by the scheduled `metrics:snapshot`
 * command. That keeps the endpoint safe to scrape every few seconds — including during a
 * database incident, which is when an operator most wants to look at it — and means adding a
 * scraper never adds load to the database.
 */
class MetricsController extends Controller
{
    public function __construct(private readonly MetricsCollector $metrics) {}

    public function index(Request $request): Response
    {
        $token = (string) config('rustdesk.metrics_token', '');

        // No token configured ⇒ the endpoint is off and indistinguishable from "not found".
        if ($token === '') {
            abort(404);
        }

        // Constant-time comparison so the token cannot be recovered from response timing.
        if (! hash_equals($token, (string) $request->bearerToken())) {
            return response('Unauthorized', 401);
        }

        return response($this->metrics->exposition(), 200)
            ->header('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')
            // Values change on every scrape; a shared cache must never hold them.
            ->header('Cache-Control', 'no-store');
    }
}
