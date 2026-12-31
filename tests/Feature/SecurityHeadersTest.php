<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Baseline browser hardening on the admin console, plus the deployment-level guards that live in
 * the runtime Nginx template and the standalone web viewer.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_pages_send_baseline_security_headers(): void
    {
        $response = $this->get('/admin/login')->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->assertHeader('Permissions-Policy', SecurityHeaders::PERMISSIONS_POLICY);
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_permissions_policy_denies_the_features_the_console_never_uses(): void
    {
        $policy = (string) $this->get('/admin/login')->assertOk()->headers->get('Permissions-Policy');

        foreach (['camera', 'microphone', 'geolocation', 'usb', 'serial', 'hid', 'payment', 'display-capture'] as $feature) {
            $this->assertStringContainsString($feature.'=()', $policy, "Permissions-Policy must deny {$feature}.");
        }
    }

    public function test_permissions_policy_allows_webauthn_for_this_origin_only(): void
    {
        $policy = (string) $this->get('/admin/login')->assertOk()->headers->get('Permissions-Policy');

        // The console offers passkeys on the sign-in and account-security pages; the features
        // must stay enabled for same-origin scripts, never for cross-origin frames.
        $this->assertStringContainsString('publickey-credentials-get=(self)', $policy);
        $this->assertStringContainsString('publickey-credentials-create=(self)', $policy);
        $this->assertStringNotContainsString('publickey-credentials-get=()', $policy);
        $this->assertStringNotContainsString('publickey-credentials-create=()', $policy);
    }

    /**
     * The browser viewer runs in a same-origin frame and asks for fullscreen, audio playback and
     * clipboard writes. Denying any of those in the document policy would break features the
     * console ships, so they must stay unlisted (default allowlist: this origin) while the frame's
     * own `allow` attribute keeps granting them.
     */
    public function test_permissions_policy_keeps_what_the_browser_viewer_needs(): void
    {
        $policy = (string) $this->get('/admin/login')->assertOk()->headers->get('Permissions-Policy');

        foreach (['fullscreen', 'autoplay', 'clipboard-write', 'clipboard-read'] as $feature) {
            $this->assertStringNotContainsString($feature, $policy, "The viewer needs {$feature}; do not deny it.");
        }

        $frame = (string) file_get_contents(base_path('resources/views/admin/web_client/remote.blade.php'));
        $this->assertStringContainsString('allow="fullscreen; autoplay; clipboard-write"', $frame);
    }

    public function test_hsts_is_only_sent_over_https(): void
    {
        $this->withServerVariables(['HTTPS' => 'on'])
            ->get('https://localhost/admin/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_runtime_nginx_hides_the_standalone_viewer_and_redacts_oidc_secrets_from_logs(): void
    {
        $template = (string) file_get_contents(base_path('docker/nginx.conf.template'));

        $this->assertMatchesRegularExpression(
            '#location = /assets/webclient/src/ui/viewer\.html \{\s*return 404;#',
            $template,
        );
        $this->assertStringContainsString('oidc/auth-query|oauth/callback|oidc/callback', $template);
        $this->assertStringContainsString('$rd_log_request_uri', $template);
        $this->assertStringNotContainsString('"$request"', $template);
    }

    public function test_standalone_viewer_fails_closed_and_never_takes_server_identity_from_the_url(): void
    {
        $source = (string) file_get_contents(base_path('web-client/src/ui/viewer.js'));

        $this->assertStringContainsString('requireEncryption: true,', $source);
        $this->assertStringContainsString("for (const k of ['peer', 'mode'])", $source);
        $this->assertStringNotContainsString("for (const k of ['host', 'peer', 'key', 'mode'])", $source);
    }
}
