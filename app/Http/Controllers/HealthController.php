<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Readiness probe for uptime monitors, load balancers and the blackbox rule set in
 * `deploy/monitoring/`: GET /healthz.
 *
 * Unauthenticated by design — a probe cannot carry a bearer token — so the response says only
 * whether the application can reach its database. No version, no hostname, no driver, no
 * exception text: this endpoint is reachable from anywhere that can reach the app, and the
 * useful signal is a status code. `/metrics` carries the numbers, behind its token.
 *
 * The connection timeout in config/database.php bounds the wait, so an unreachable database
 * turns into a 503 rather than a probe that hangs until the monitor itself times out.
 */
class HealthController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            // The cheapest statement that proves the connection and the credentials work.
            DB::connection()->select('SELECT 1');
        } catch (Throwable $e) {
            // Class only: a driver exception message can contain the DSN, and a DSN contains
            // the password. The status code is what the monitor reacts to.
            Log::warning('Health check failed: database unreachable', ['exception' => $e::class]);

            return $this->respond(['status' => 'error', 'component' => 'database'], 503);
        }

        return $this->respond(['status' => 'ok'], 200);
    }

    /**
     * @param  array<string, string>  $body
     */
    private function respond(array $body, int $status): JsonResponse
    {
        return response()
            ->json($body, $status)
            ->header('Cache-Control', 'no-store');
    }
}
