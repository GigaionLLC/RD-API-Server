<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser hardening for the admin console and other web routes.
 *
 * - `X-Content-Type-Options: nosniff` stops MIME sniffing of responses.
 * - `Referrer-Policy: strict-origin-when-cross-origin` keeps paths and query strings on-site.
 * - `Content-Security-Policy: frame-ancestors 'self'` (plus the legacy `X-Frame-Options`) lets
 *   the console frame its own pages (the browser viewer) but no other origin frame the console.
 * - `Cross-Origin-Opener-Policy: same-origin` isolates the console's browsing context from
 *   cross-origin windows (the console opens no cross-origin popups that need `opener`).
 * - `Permissions-Policy` denies powerful features the console and browser viewer never use
 *   (camera, microphone, geolocation, USB/serial/HID…). Fullscreen, autoplay, the clipboard and
 *   WebAuthn (passkeys) stay allowed for this origin because the viewer and passkey ceremonies
 *   need them.
 * - `Strict-Transport-Security` is sent only on HTTPS requests, so plain-HTTP and LAN
 *   deployments are never pinned to HTTPS by accident.
 *
 * Headers a response already set (for example the viewer frame's stricter Referrer-Policy) are
 * left untouched.
 */
class SecurityHeaders
{
    /**
     * Features denied to every origin. The web viewer uses fullscreen, autoplay (audio),
     * clipboard read/write and keyboard lock; none of those are listed, so they keep the browser
     * default (allowed for this origin and its same-origin frames). Passkey registration and
     * sign-in need WebAuthn, so the two public-key credential features are same-origin only
     * rather than denied. Remote "camera view" in the viewer is a remote-host stream and needs no
     * local camera permission.
     */
    public const PERMISSIONS_POLICY = 'accelerometer=(), ambient-light-sensor=(), bluetooth=(), camera=(), '
        .'display-capture=(), geolocation=(), gyroscope=(), hid=(), magnetometer=(), microphone=(), '
        .'midi=(), payment=(), publickey-credentials-create=(self), publickey-credentials-get=(self), '
        .'serial=(), usb=(), xr-spatial-tracking=()';

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Permissions-Policy' => self::PERMISSIONS_POLICY,
        ];
        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        $csp = (string) $response->headers->get('Content-Security-Policy', '');
        if (! str_contains($csp, 'frame-ancestors')) {
            $response->headers->set(
                'Content-Security-Policy',
                trim($csp === '' ? "frame-ancestors 'self'" : rtrim($csp, '; ')."; frame-ancestors 'self'"),
            );
        }

        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
