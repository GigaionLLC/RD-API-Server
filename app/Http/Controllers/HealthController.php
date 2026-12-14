<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /healthz — liveness + database readiness for container health checks, load balancers and
 * the blackbox rule set in `deploy/monitoring/`.
 *
 * Returns 200 `{"status":"ok"}` when the database answers a trivial query, otherwise 503
 * `{"status":"unavailable"}`. Nothing about the failure (driver message, host, version) is
 * returned; only the exception class is logged, because a PDO message carries the DSN and a DSN
 * carries the password. Runs without the web middleware group, so a probe never starts a
 * session, sets a cookie or writes a session row.
 *
 * The connection timeout in config/database.php bounds the wait, so an unreachable database
 * turns into a 503 rather than a probe that hangs until the monitor itself times out.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];

        try {
            // The cheapest statement that proves the connection and the credentials work.
            DB::connection()->select('SELECT 1');
        } catch (Throwable $e) {
            Log::warning('Health check: database unavailable', ['exception' => $e::class]);

            return response()->json(['status' => 'unavailable'], 503, $headers);
        }

        return response()->json(['status' => 'ok'], 200, $headers);
    }
}
