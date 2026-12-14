<?php

namespace App\Support;

use App\Models\LoginLog;
use Illuminate\Support\Carbon;

/**
 * Failed sign-ins in the recent past, for the dashboard.
 *
 * `login_logs` is a sign-in attempt log: every console and client attempt writes one row with a
 * `status` (`success` or `failure`) and, for a rejection, the attempt's method and reason
 * (App\Services\LoginAttemptRecorder). The dashboard tile therefore only has to count the
 * failures in the window — there is one shape, so there is nothing to sniff here.
 */
final class SignInFailures
{
    /**
     * Count failed sign-in attempts recorded since $since.
     *
     * Rows written before the attempt log existed are successes (the migration backfilled the
     * `success` default), so they are correctly excluded.
     */
    public function countSince(Carbon $since): int
    {
        return LoginLog::query()
            ->where('status', LoginLog::STATUS_FAILURE)
            ->where('created_at', '>=', $since)
            ->count();
    }
}
