<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /healthz — liveness + database readiness for container health checks and load balancers.
 *
 * Returns 200 `{"status":"ok"}` when the database answers a trivial query, otherwise 503
 * `{"status":"unavailable"}`. Nothing about the failure (driver message, host, version) is
 * returned; only the exception class is logged. Runs without the web middleware group, so a
 * probe never starts a session, sets a cookie or writes a session row.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];

        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            Log::warning('Health check: database unavailable', ['exception' => $e::class]);

            return response()->json(['status' => 'unavailable'], 503, $headers);
        }

        return response()->json(['status' => 'ok'], 200, $headers);
    }
}
