<?php

namespace App\Services;

use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one `login_logs` row per sign-in attempt (console password/LDAP/SSO/second factor and
 * client `/api/login`).
 *
 * Every attempt writes exactly one row whether or not the account exists, so recording adds the
 * same cost to every path and cannot become a timing oracle. The password is never passed in.
 * Free-text values from the request (attempted name, user agent, device fields) are truncated
 * and stripped of control characters before storage. A failed write is logged without the
 * attempted name and never breaks the sign-in itself.
 */
class LoginAttemptRecorder
{
    public const USERNAME_MAX = 100;

    public const USER_AGENT_MAX = 255;

    private const FIELD_MAX = 191;

    /**
     * @param  array{type?: string, client?: string, device_id?: string|null, uuid?: string|null, platform?: string|null, auth_token_id?: int|null}  $context
     */
    public function success(Request $request, string $method, ?User $user, ?string $username = null, array $context = []): void
    {
        $this->write($request, LoginLog::STATUS_SUCCESS, $method, $user?->getKey(), $username ?? $user?->username, null, $context);
    }

    /**
     * @param  string  $reason  short machine-readable reason, e.g. `invalid_credentials`
     * @param  array{type?: string, client?: string, device_id?: string|null, uuid?: string|null, platform?: string|null, auth_token_id?: int|null}  $context
     */
    public function failure(Request $request, string $method, string $reason, ?int $userId, ?string $username, array $context = []): void
    {
        $this->write($request, LoginLog::STATUS_FAILURE, $method, $userId, $username, $reason, $context);
    }

    /**
     * Record a rejection that can repeat at request rate without new information (throttled or
     * locked-out attempts, stale challenge posts) at most once per `$seconds` for `$dedupeKey`,
     * so a flood against a throttled account cannot grow the table at request rate.
     *
     * @param  array{type?: string, client?: string, device_id?: string|null, uuid?: string|null, platform?: string|null, auth_token_id?: int|null}  $context
     */
    public function failureOnce(string $dedupeKey, int $seconds, Request $request, string $method, string $reason, ?int $userId, ?string $username, array $context = []): void
    {
        try {
            $first = Cache::add('login-log-once:'.hash('sha256', $reason.'|'.$dedupeKey), 1, max(1, $seconds));
        } catch (Throwable) {
            $first = true;
        }
        if ($first) {
            $this->failure($request, $method, $reason, $userId, $username, $context);
        }
    }

    /**
     * Context for a client `/api/login` attempt: device identity from the request body.
     *
     * @return array{type: string, client: string, device_id: string|null, uuid: string|null, platform: string|null}
     */
    public static function clientContext(Request $request): array
    {
        $device = $request->input('deviceInfo', []);
        $device = is_array($device) ? $device : [];
        $type = is_string($device['type'] ?? null) ? $device['type'] : '';

        return [
            'type' => LoginLog::TYPE_ACCOUNT,
            'client' => self::clean($type, 32) ?? LoginLog::CLIENT_API,
            'device_id' => self::clean($request->input('id'), self::FIELD_MAX),
            'uuid' => self::clean($request->input('uuid'), self::FIELD_MAX),
            'platform' => self::clean($device['os'] ?? null, self::FIELD_MAX),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(Request $request, string $status, string $method, mixed $userId, ?string $username, ?string $reason, array $context): void
    {
        try {
            LoginLog::create([
                'user_id' => is_numeric($userId) ? (int) $userId : null,
                'type' => (string) ($context['type'] ?? LoginLog::TYPE_ACCOUNT),
                'status' => $status,
                'method' => $method,
                'username' => self::clean($username, self::USERNAME_MAX),
                'failure_reason' => $reason === null ? null : self::clean($reason, 64),
                'client' => (string) ($context['client'] ?? LoginLog::CLIENT_CONSOLE),
                'device_id' => $context['device_id'] ?? null,
                'uuid' => $context['uuid'] ?? null,
                'ip' => $request->ip(),
                'user_agent' => self::clean($request->userAgent(), self::USER_AGENT_MAX),
                'platform' => $context['platform'] ?? null,
                'auth_token_id' => $context['auth_token_id'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::warning('Sign-in attempt could not be recorded', [
                'status' => $status,
                'method' => $method,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Strip control characters and cut to a column-safe length. Returns null for empty input.
     */
    private static function clean(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($value, 'UTF-8')));
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }
}
