<?php

namespace App\Http\Controllers;

use App\Services\InstallGuideService;
use App\Services\InstallShareService;
use App\Support\ServerConnectionDefaults;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A public install link (`/s/<token>`): the same install content the signed-in page shows, for
 * someone who has no account here.
 *
 * The page is anonymous by definition, so it carries nothing that belongs to the console. Every
 * refusal — unknown token, revoked, expired, view ceiling reached, sharing switched off — is the
 * same generic 404, because telling a visitor *which* rule they hit would turn the address into an
 * oracle for guessing tokens.
 *
 * Two layers of protection sit in front of the content: the route's per-IP rate limit
 * (`throttle:install-share`), and the fact that a view is claimed with one conditional UPDATE
 * before anything is rendered, so a burst cannot exceed the view ceiling.
 */
class PublicInstallShareController extends Controller
{
    public function __construct(
        private readonly InstallShareService $shares,
        private readonly InstallGuideService $guide,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $link = $this->shares->claimView($token, $request->ip());

        if ($link === null) {
            return $this->unavailable();
        }

        $requested = $request->query('os');

        $data = $this->guide->guide(
            ServerConnectionDefaults::for($request),
            is_string($requested) ? $requested : null,
            $request->userAgent(),
        );

        $response = response()->view('install.public', [
            'guide' => $data,
            'expiresAt' => $link->expires_at,
            'viewsLeft' => $link->max_views === null ? null : max(0, $link->max_views - $link->views),
        ]);

        // Nobody may index, cache or replay a share link. `no-store` also stops a browser's back
        // button from showing a link that has since been revoked.
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * The one answer every unusable token gets.
     *
     * A plain 404 with a page that names no reason, so an expired, a revoked, an exhausted and a
     * never-existing link are indistinguishable from outside.
     */
    private function unavailable(): Response
    {
        $response = response()->view('install.unavailable', [], 404);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
