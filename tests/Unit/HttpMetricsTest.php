<?php

namespace Tests\Unit;

use App\Support\HttpMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The label values the /metrics counters use.
 *
 * A mislabelled status is not a cosmetic bug: `status="4xx"` for an answered request would
 * hide it from the 5xx-rate alert, and an unbounded label value would create one time series
 * per URL. Both are decided here, away from HTTP, so they can be pinned exactly.
 */
class HttpMetricsTest extends TestCase
{
    public function test_surfaces_are_classified_by_path(): void
    {
        $this->assertSame(HttpMetrics::GROUP_CONSOLE, HttpMetrics::group('admin/devices'));
        $this->assertSame(HttpMetrics::GROUP_API, HttpMetrics::group('api/heartbeat'));
        $this->assertSame(HttpMetrics::GROUP_AUTH, HttpMetrics::group('admin/login'));
        $this->assertSame(HttpMetrics::GROUP_AUTH, HttpMetrics::group('api/login'));
        $this->assertSame(HttpMetrics::GROUP_AUTH, HttpMetrics::group('admin/2fa/challenge'));
        $this->assertSame(HttpMetrics::GROUP_AUTH, HttpMetrics::group('admin/sso/keycloak/callback'));
        $this->assertSame(HttpMetrics::GROUP_AUTH, HttpMetrics::group('api/oidc/auth'));
        $this->assertSame(HttpMetrics::GROUP_OTHER, HttpMetrics::group('/'));
        $this->assertSame(HttpMetrics::GROUP_OTHER, HttpMetrics::group('up'));
    }

    public function test_only_the_monitoring_endpoints_are_ignored(): void
    {
        $this->assertTrue(HttpMetrics::isIgnored('/metrics'));
        $this->assertTrue(HttpMetrics::isIgnored('healthz'));
        $this->assertTrue(HttpMetrics::isIgnored('/up'));
        $this->assertFalse(HttpMetrics::isIgnored('admin/metrics-report'));
        $this->assertFalse(HttpMetrics::isIgnored('api/heartbeat'));
    }

    public function test_status_classes_cover_the_whole_range(): void
    {
        $this->assertSame(HttpMetrics::STATUS_2XX, HttpMetrics::statusClass(200));
        $this->assertSame(HttpMetrics::STATUS_2XX, HttpMetrics::statusClass(204));
        $this->assertSame(HttpMetrics::STATUS_3XX, HttpMetrics::statusClass(302));
        $this->assertSame(HttpMetrics::STATUS_4XX, HttpMetrics::statusClass(403));
        $this->assertSame(HttpMetrics::STATUS_4XX, HttpMetrics::statusClass(429));
        $this->assertSame(HttpMetrics::STATUS_5XX, HttpMetrics::statusClass(500));
        $this->assertSame(HttpMetrics::STATUS_5XX, HttpMetrics::statusClass(503));
        $this->assertSame(HttpMetrics::STATUS_OTHER, HttpMetrics::statusClass(100));
    }

    public function test_a_client_login_is_classified_from_the_contract_body(): void
    {
        // The RustDesk client contract answers failures with HTTP 200 and an `error` key, so
        // the status line cannot be trusted to tell success from failure.
        $this->assertSame(HttpMetrics::RESULT_SUCCESS, HttpMetrics::loginResult(
            $this->request(),
            new JsonResponse(['access_token' => 'token', 'type' => 'access_token']),
        ));

        $this->assertSame(HttpMetrics::RESULT_FAILURE, HttpMetrics::loginResult(
            $this->request(),
            new JsonResponse(['error' => 'Invalid username or password']),
        ));

        $this->assertSame(HttpMetrics::RESULT_CHALLENGE, HttpMetrics::loginResult(
            $this->request(),
            new JsonResponse(['type' => 'email_check', 'secret' => 'challenge']),
        ));

        $this->assertSame(HttpMetrics::RESULT_THROTTLED, HttpMetrics::loginResult(
            $this->request(),
            new JsonResponse(['error' => 'Too many login attempts'], 429),
        ));

        // An empty or unexpected body is not a sign-in.
        $this->assertSame(HttpMetrics::RESULT_FAILURE, HttpMetrics::loginResult(
            $this->request(),
            new JsonResponse(['unexpected' => true]),
        ));
    }

    public function test_a_console_login_is_classified_from_the_redirect(): void
    {
        // The console re-renders the form on failure and redirects to the challenge step when
        // a second factor is pending; neither is authenticated, so the location decides.
        $this->assertSame(HttpMetrics::RESULT_CHALLENGE, HttpMetrics::loginResult(
            $this->request(),
            new RedirectResponse('/admin/2fa/challenge'),
        ));

        $this->assertSame(HttpMetrics::RESULT_FAILURE, HttpMetrics::loginResult(
            $this->request(),
            new RedirectResponse('/admin/login'),
        ));

        $this->assertSame(HttpMetrics::RESULT_FAILURE, HttpMetrics::loginResult(
            $this->request(),
            new Response('', 500),
        ));
    }

    private function request(): Request
    {
        return Request::create('/api/login', 'POST');
    }
}
