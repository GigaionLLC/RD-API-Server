<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Failed sign-ins in the recent past, for the dashboard.
 *
 * `login_logs` records successful sign-ins today; the failure half of the story is being added
 * by another change, so the column that marks a failed attempt is not fixed yet. Rather than
 * guess and silently count nothing, this reads the table's columns once and then uses the best
 * signal the schema actually has:
 *
 *   1. a boolean-ish `success` column — the explicit form;
 *   2. a `status` / `result` column — compared against a failure vocabulary;
 *   3. otherwise `type` — the only field a failure could be written to today.
 *
 * That keeps the tile honest at zero until failures are recorded, and correct afterwards
 * without a second change here. One schema read per render, so it costs the dashboard a single
 * extra query.
 */
final class SignInFailures
{
    /** Values a status/result column could hold for a rejected attempt. */
    private const FAILURE_WORDS = [
        'fail', 'failed', 'failure', 'denied', 'rejected', 'invalid', 'error', 'blocked', 'throttled',
    ];

    /**
     * Count failed sign-in attempts recorded since $since.
     */
    public function countSince(Carbon $since): int
    {
        if (! Schema::hasTable('login_logs')) {
            return 0;
        }

        $columns = Schema::getColumnListing('login_logs');

        return $this->query($columns)
            ->where('created_at', '>=', $since)
            ->count();
    }

    /**
     * @param  list<string>  $columns
     */
    private function query(array $columns): Builder
    {
        $query = DB::table('login_logs');

        if (in_array('success', $columns, true)) {
            return $query->where(function (Builder $q): void {
                $q->where('success', false)->orWhere('success', 0);
            });
        }

        foreach (['status', 'result'] as $column) {
            if (in_array($column, $columns, true)) {
                return $query->whereIn(DB::raw('LOWER('.$column.')'), self::FAILURE_WORDS);
            }
        }

        // No dedicated failure column: the type is the only place a failure can be spelled.
        return $query->where(function (Builder $q): void {
            $q->whereIn(DB::raw('LOWER(type)'), self::FAILURE_WORDS)
                ->orWhere('type', 'like', '%fail%')
                ->orWhere('type', 'like', '%denied%');
        });
    }
}
