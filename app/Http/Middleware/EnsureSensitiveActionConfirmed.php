<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SensitiveActionConfirmation;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a fresh identity confirmation before a sensitive console change.
 *
 * "Sensitive" means the change can hand out a durable credential (an API key), decide who may
 * administer the server (roles, SSO mappings, providers) or take an account away (deleting a
 * user, replacing their password). A session that was signed in ten minutes — or ten days — ago
 * is not proof that the person at the keyboard is the account holder, so those routes ask for a
 * factor again and remember the answer for a short window
 * (App\Support\SensitiveActionConfirmation).
 *
 * Before redirecting, the page the form lives on is remembered: the operator confirms, lands
 * back where they started, and submits the action again. Replaying a finished POST is worse
 * than asking them to click twice.
 */
final class EnsureSensitiveActionConfirmed
{
    /** Session key Laravel's `redirect()->intended()` reads. */
    private const INTENDED_KEY = 'url.intended';

    public function __construct(private readonly SensitiveActionConfirmation $confirmation) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        if ($this->confirmation->isConfirmed($request->session(), $user)) {
            return $next($request);
        }

        $request->session()->put(self::INTENDED_KEY, $this->returnUrl($request));

        if ($request->expectsJson()) {
            // 423 Locked: the action is refused until the operator re-confirms, and the envelope
            // tells the page script where to send them instead of guessing at an error.
            return $this->lockedJson();
        }

        return $this->redirectToConfirmation();
    }

    private function lockedJson(): JsonResponse
    {
        return response()->json([
            'error' => 'Confirm your identity to continue.',
            'redirect' => route('admin.confirm.show'),
        ], 423);
    }

    private function redirectToConfirmation(): RedirectResponse
    {
        return redirect()->route('admin.confirm.show');
    }

    /**
     * The console page to come back to: the referrer when it is our own console, otherwise the
     * dashboard. Anything else — a third-party referrer, an absolute URL, a non-console path —
     * is discarded, so a crafted link cannot turn the confirmation page into an open redirect.
     */
    private function returnUrl(Request $request): string
    {
        $referer = (string) $request->headers->get('referer', '');
        if ($referer === '') {
            return route('admin.dashboard');
        }

        $target = parse_url($referer);
        $origin = parse_url($request->getSchemeAndHttpHost());
        if (! is_array($target) || ! is_array($origin)
            || strcasecmp((string) ($target['scheme'] ?? ''), (string) ($origin['scheme'] ?? '')) !== 0
            || strcasecmp((string) ($target['host'] ?? ''), (string) ($origin['host'] ?? '')) !== 0
            || ($target['port'] ?? null) !== ($origin['port'] ?? null)) {
            return route('admin.dashboard');
        }

        $path = (string) ($target['path'] ?? '');
        if (! str_starts_with($path, '/admin') || str_contains($path, '//')) {
            return route('admin.dashboard');
        }

        return $referer;
    }
}
