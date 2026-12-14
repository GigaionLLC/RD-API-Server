<?php

namespace App\Listeners;

use App\Services\MetricsCollector;
use App\Support\HttpMetrics;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records one request into the counters the `/metrics` exposition reads.
 *
 * Hooks `RequestHandled` rather than middleware on purpose. That event is dispatched by the
 * HTTP kernel after the exception handler has rendered a failure, so a controller that throws
 * is counted as the 500 the client actually received, and there is no second copy of the
 * framework's exception-to-status mapping to drift out of date. A middleware would have to
 * either miss rendered errors or guess statuses from exception classes.
 *
 * Everything here is best-effort: a request must never fail because counting it failed.
 *
 * Discovered from `app/Listeners` by the framework's event discovery, so there is exactly one
 * registration. Registering it by hand as well double-counts every request — the counters in
 * tests/metrics are what catch that if it is ever done again.
 */
final class RecordRequestMetrics
{
    public function __construct(private readonly MetricsCollector $metrics) {}

    public function handle(RequestHandled $event): void
    {
        /** @var Request $request */
        $request = $event->request;

        /** @var Response $response */
        $response = $event->response;

        try {
            $path = $request->path();

            if (HttpMetrics::isIgnored($path)) {
                return;
            }

            $this->metrics->increment(MetricsCollector::HTTP_REQUESTS, [
                'group' => HttpMetrics::group($path),
                'status' => HttpMetrics::statusClass($response->getStatusCode()),
            ]);

            if (HttpMetrics::isLoginAttempt($request)) {
                $this->metrics->increment(MetricsCollector::LOGIN_ATTEMPTS, [
                    'result' => HttpMetrics::loginResult($request, $response),
                ]);
            }

            if ($request->isMethod('POST') && trim($path, '/') === 'api/heartbeat') {
                $this->metrics->increment(MetricsCollector::CLIENT_HEARTBEATS);
            }
        } catch (Throwable $e) {
            Log::debug('Request metrics could not be recorded', ['error' => $e->getMessage()]);
        }
    }
}
