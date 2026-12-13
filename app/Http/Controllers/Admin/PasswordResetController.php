<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordResetService;
use App\Support\AccountPasswordPolicy;
use App\Support\LoginThrottle;
use App\Support\MailAvailability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password recovery for the admin console (guest).
 *
 * Two properties matter more than the happy path. First, the request step answers the same way
 * whether or not the address belongs to an account, so it cannot be used to enumerate operators.
 * Second, the link is single-use and expires on its own: it is a signed URL carrying a token
 * whose hash lives in the database, and the row is deleted the moment it is spent.
 */
class PasswordResetController extends Controller
{
    /** Reset requests allowed per source. */
    private const REQUEST_ATTEMPTS = 5;

    private const REQUEST_DECAY_SECONDS = 900;

    /** Submissions allowed per source and account. */
    private const SUBMIT_ATTEMPTS = 10;

    private const SUBMIT_DECAY_SECONDS = 300;

    public function __construct(private readonly PasswordResetService $resets) {}

    public function showForgot(Request $request): View|RedirectResponse
    {
        if (! MailAvailability::configured()) {
            return $this->mailUnavailable();
        }

        return view('admin.password.forgot');
    }

    /**
     * Send a reset link. Always the same answer, whatever actually happened.
     */
    public function send(Request $request): RedirectResponse
    {
        if (! MailAvailability::configured()) {
            return $this->mailUnavailable();
        }

        $key = 'admin-password-reset:'.LoginThrottle::ipBucket($request->ip());
        if (RateLimiter::tooManyAttempts($key, self::REQUEST_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'email' => "Too many reset requests. Try again in {$seconds} seconds.",
            ]);
        }
        RateLimiter::hit($key, self::REQUEST_DECAY_SECONDS);

        $address = Str::lower(trim((string) $request->input('email')));
        if ($address !== '' && mb_strlen($address) <= 255) {
            // A malformed address simply matches nothing; it is not a validation error, because
            // a validation error would say the input shape was accepted for lookup.
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [$address])
                ->orderBy('id')
                ->first();

            if ($user instanceof User && $this->resets->eligible($user)) {
                $this->resets->send($user);
            }
        }

        return back()->with(
            'status',
            'If an account matches that address, we have sent a password reset link. It is valid for '
            .PasswordResetService::TTL_MINUTES.' minutes and can be used once.',
        );
    }

    /**
     * The form behind the emailed link. The signature proves the link was the one we mailed and
     * has not been edited; the stored token hash proves it has not been spent.
     */
    public function showForm(Request $request, int $account, string $token): Response|RedirectResponse
    {
        if (! MailAvailability::configured()) {
            return $this->mailUnavailable();
        }

        if (! $request->hasValidSignature()) {
            return $this->invalidLink();
        }

        if (! $this->resets->resolve($account, $token) instanceof User) {
            return $this->invalidLink();
        }

        // The token is in the page, so it must not be cached or leak through a referrer.
        return response()->view('admin.password.reset', [
            'account' => $account,
            'token' => $token,
            'minLength' => AccountPasswordPolicy::MIN_LENGTH,
            'maxLength' => AccountPasswordPolicy::MAX_LENGTH,
            'ttl' => PasswordResetService::TTL_MINUTES,
        ])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        if (! MailAvailability::configured()) {
            return $this->mailUnavailable();
        }

        $data = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'token' => ['required', 'string', 'max:200'],
            'password' => [...AccountPasswordPolicy::rules(), 'confirmed'],
        ]);

        $account = (int) $data['account'];
        $key = 'admin-password-reset-submit:'.$account.'|'.LoginThrottle::ipBucket($request->ip());
        if (RateLimiter::tooManyAttempts($key, self::SUBMIT_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withErrors([
                'password' => "Too many attempts. Try again in {$seconds} seconds.",
            ]);
        }

        $user = $this->resets->resolve($account, (string) $data['token']);
        if (! $user instanceof User) {
            RateLimiter::hit($key, self::SUBMIT_DECAY_SECONDS);

            return $this->invalidLink();
        }

        $this->resets->reset($user, (string) $data['password']);
        RateLimiter::clear($key);

        return redirect()->route('admin.login')->with(
            'status',
            'Your password has been reset and every other session has been signed out. Sign in with the new password.',
        );
    }

    private function mailUnavailable(): RedirectResponse
    {
        return redirect()->route('admin.login')->withErrors([
            'username' => 'Password reset by email is not available: this server has no mail transport configured. Ask an administrator to reset the password.',
        ]);
    }

    private function invalidLink(): RedirectResponse
    {
        return redirect()->route('admin.password.request')->withErrors([
            'email' => 'That password reset link is invalid, has already been used, or has expired. Request a new one.',
        ]);
    }
}
