<?php

namespace App\Support;

use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a request/response pair into the label values the HTTP counters use.
 *
 * The label sets have to be *bounded*: a counter labelled with a raw path would create one
 * time series per URL (including every device id), which is how a metrics endpoint becomes
 * the thing that takes the server down. So every value returned from here comes from a fixed
 * list — surface, status class, sign-in outcome — and nothing is derived from user input.
 *
 * This class is deliberately pure and separate from the middleware so the classification can
 * be tested without sending a request: mislabelling a 5xx as a 2xx would silently disable an
 * alert, and that is worth a test of its own.
 */
final class HttpMetrics
{
    public const GROUP_CONSOLE = 'console';

    public const GROUP_API = 'api';

    public const GROUP_AUTH = 'auth';

    public const GROUP_OTHER = 'other';

    /** @var array<int, string> */
    public const GROUPS = [self::GROUP_CONSOLE, self::GROUP_API, self::GROUP_AUTH, self::GROUP_OTHER];

    public const STATUS_2XX = '2xx';

    public const STATUS_3XX = '3xx';

    public const STATUS_4XX = '4xx';

    public const STATUS_5XX = '5xx';

    public const STATUS_OTHER = 'other';

    /** @var array<int, string> */
    public const STATUSES = [self::STATUS_2XX, self::STATUS_3XX, self::STATUS_4XX, self::STATUS_5XX, self::STATUS_OTHER];

    public const RESULT_SUCCESS = 'success';

    public const RESULT_FAILURE = 'failure';

    public const RESULT_THROTTLED = 'throttled';

    public const RESULT_CHALLENGE = 'challenge';

    /** @var array<int, string> */
    public const RESULTS = [self::RESULT_SUCCESS, self::RESULT_FAILURE, self::RESULT_THROTTLED, self::RESULT_CHALLENGE];

    /**
     * Routes that exist to be polled by monitoring. Counting them would make the scrape loop
     * look like application traffic and skew every rate on the graphs.
     *
     * @var array<int, string>
     */
    private const IGNORED_PATHS = ['metrics', 'healthz', 'up'];

    /** Sign-in endpoints: the surfaces where a credential is submitted or a factor confirmed. */
    private const AUTH_EXACT = ['admin/login', 'api/login'];

    /** @var array<int, string> */
    private const AUTH_PREFIXES = ['admin/sso/', 'admin/2fa/', 'api/oidc/', 'api/oauth/'];

    /** Endpoints whose outcome is a sign-in attempt worth counting. */
    private const LOGIN_POSTS = ['admin/login', 'api/login'];

    public static function isIgnored(string $path): bool
    {
        return in_array(trim($path, '/'), self::IGNORED_PATHS, true);
    }

    /**
     * Which part of the application answered: the admin console, the client API, a sign-in
     * path (on either surface), or something else.
     */
    public static function group(string $path): string
    {
        $path = trim($path, '/');

        if (self::isAuthPath($path)) {
            return self::GROUP_AUTH;
        }

        if (str_starts_with($path, 'api/')) {
            return self::GROUP_API;
        }

        if (str_starts_with($path, 'admin/')) {
            return self::GROUP_CONSOLE;
        }

        return self::GROUP_OTHER;
    }

    public static function statusClass(int $status): string
    {
        return match (true) {
            $status >= 200 && $status < 300 => self::STATUS_2XX,
            $status >= 300 && $status < 400 => self::STATUS_3XX,
            $status >= 400 && $status < 500 => self::STATUS_4XX,
            $status >= 500 && $status < 600 => self::STATUS_5XX,
            default => self::STATUS_OTHER,
        };
    }

    /** Whether this request is a sign-in attempt whose outcome should be counted. */
    public static function isLoginAttempt(Request $request): bool
    {
        return $request->isMethod('POST')
            && in_array(trim($request->path(), '/'), self::LOGIN_POSTS, true);
    }

    /**
     * Classify a sign-in attempt from what the client got back.
     *
     * The client API answers every failure with HTTP 200 and an `error` key (that is the
     * RustDesk contract), so the status line alone is not enough: the body is the outcome.
     * The console answers with a redirect, so whether the request ended authenticated is the
     * decisive fact, with the second-factor challenge checked first because it is a redirect
     * that deliberately logs the user back out.
     */
    public static function loginResult(Request $request, Response $response): string
    {
        $status = $response->getStatusCode();

        if ($status === 429) {
            return self::RESULT_THROTTLED;
        }

        if ($status >= 500) {
            return self::RESULT_FAILURE;
        }

        if ($response instanceof JsonResponse) {
            $body = $response->getData(true);
            if (! is_array($body)) {
                return self::RESULT_FAILURE;
            }

            if (array_key_exists('error', $body)) {
                return self::RESULT_FAILURE;
            }

            // `type` is the client contract's discriminator: a token, or a challenge to answer.
            return match ($body['type'] ?? null) {
                'access_token' => self::RESULT_SUCCESS,
                'email_check' => self::RESULT_CHALLENGE,
                default => self::RESULT_FAILURE,
            };
        }

        if (self::consoleSessionIsAuthenticated()) {
            return self::RESULT_SUCCESS;
        }

        if ($response instanceof RedirectResponse
            && str_contains((string) $response->headers->get('Location'), '/2fa/')) {
            return self::RESULT_CHALLENGE;
        }

        return self::RESULT_FAILURE;
    }

    /**
     * Whether the request ended with someone signed in to the console.
     *
     * The guard is read through the container rather than the `Auth` facade so this class
     * stays usable (and testable) without a booted application: a plain PHPUnit test gets
     * `false` instead of "a facade root has not been set".
     */
    private static function consoleSessionIsAuthenticated(): bool
    {
        $container = Container::getInstance();

        if (! $container->bound('auth')) {
            return false;
        }

        return (bool) $container->make('auth')->guard()->check();
    }

    private static function isAuthPath(string $path): bool
    {
        if (in_array($path, self::AUTH_EXACT, true)) {
            return true;
        }

        foreach (self::AUTH_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
