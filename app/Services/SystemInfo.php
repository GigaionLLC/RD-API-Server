<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The facts an operator needs before they open a bug report or plan an upgrade: what is
 * actually running, and whether the database schema matches the code in this checkout.
 *
 * The migration half matters more than it looks. `php artisan migrate` that was never run after
 * a deploy shows up as a single confusing error on one screen; the pending count here names it
 * before anyone hits the error. It is computed the way `migrate:status` does it — the files in
 * database/migrations against the `migrations` table — without booting the console kernel.
 *
 * Nothing secret is collected. The application key, database password, SMTP credentials and the
 * RustDesk private key are never read, not even to be redacted: a value that is never fetched
 * cannot leak.
 */
class SystemInfo
{
    public function __construct(private readonly ServerKeyService $serverKeys) {}

    /**
     * Application and runtime versions.
     *
     * @return array<string, string>
     */
    public function application(): array
    {
        return [
            'RD-API-Server' => (string) config('app.version', 'unknown'),
            'Laravel' => app()->version(),
            'PHP' => PHP_VERSION,
            'PHP SAPI' => PHP_SAPI,
            'Server software' => $_SERVER['SERVER_SOFTWARE'] ?? 'unknown',
            'Timezone' => (string) config('app.timezone'),
            'Locale' => (string) config('app.locale'),
        ];
    }

    /**
     * Build and deployment shape: what this process is configured to do, not what it holds.
     *
     * @return array<string, string>
     */
    public function build(): array
    {
        $key = $this->serverKeys;

        return [
            'Environment' => (string) config('app.env'),
            'Debug mode' => config('app.debug') ? 'ON — must be off in production' : 'off',
            'Cache store' => (string) config('cache.default'),
            'Queue connection' => (string) config('queue.default'),
            'Session driver' => (string) config('session.driver'),
            'Mail transport' => (string) config('mail.default'),
            'Log channel' => (string) config('logging.default'),
            'RustDesk key' => match (true) {
                ! $key->isConfigured() => 'not configured',
                $key->isMalformed() => 'MALFORMED',
                $key->isPrivate() => 'private key configured — should be the public half',
                default => 'public key, valid',
            },
        ];
    }

    /**
     * Database identity and migration state.
     *
     * @return array{
     *     reachable: bool,
     *     driver: string,
     *     version: string,
     *     applied: int,
     *     pending: int,
     *     last_migration: ?array{name: string, batch: int},
     *     error: ?string
     * }
     */
    public function schema(): array
    {
        $driver = (string) config('database.default');
        $result = [
            'reachable' => false,
            'driver' => $driver,
            'version' => '',
            'applied' => 0,
            'pending' => 0,
            'last_migration' => null,
            'error' => null,
        ];

        try {
            $result['version'] = (string) DB::selectOne('select version() as v')?->v;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();

            return $result;
        }

        $result['reachable'] = true;

        if (! Schema::hasTable('migrations')) {
            // A database that exists but was never migrated: every migration file is pending.
            $result['pending'] = count($this->migrationFiles());

            return $result;
        }

        $applied = DB::table('migrations')->get(['migration', 'batch']);
        $result['applied'] = $applied->count();

        $last = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->first(['migration', 'batch']);

        if ($last !== null) {
            $result['last_migration'] = [
                'name' => (string) $last->migration,
                'batch' => (int) $last->batch,
            ];
        }

        $ran = $applied->pluck('migration')->map(static fn ($name): string => (string) $name)->all();
        $result['pending'] = count(array_diff($this->migrationFiles(), $ran));

        return $result;
    }

    /**
     * Migration names on disk, in filename order (the order `migrate` runs them).
     *
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];

        return array_map(
            static fn (string $path): string => basename($path, '.php'),
            $files,
        );
    }

    /**
     * Whether the checkout can tell us a commit hash. A container built from a tag usually has no
     * .git directory, so "unknown" is a normal answer rather than a failure.
     */
    public function commit(): ?string
    {
        $head = base_path('.git/HEAD');
        if (! is_file($head)) {
            return null;
        }

        $ref = trim((string) @file_get_contents($head));
        if (! str_starts_with($ref, 'ref: ')) {
            return preg_match('/\A[0-9a-f]{7,40}\z/i', $ref) === 1 ? $ref : null;
        }

        $path = base_path('.git/'.substr($ref, 5));
        if (! is_file($path)) {
            return null;
        }

        $hash = trim((string) @file_get_contents($path));

        return preg_match('/\A[0-9a-f]{7,40}\z/i', $hash) === 1 ? $hash : null;
    }
}
