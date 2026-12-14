<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCredentialVersion;
use App\Models\LdapIdentity;
use App\Models\User;
use App\Models\UserThird;
use App\Services\AccountCredentialService;
use App\Support\AccountPasswordPolicy;
use App\Support\RecentAdminAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The self-service profile page: the account's own password, the pointer to its second factor,
 * and the identities it signs in with.
 *
 * Everything here acts on `$request->user()` alone — there is no route parameter to tamper with,
 * so one account cannot reach another's credential state through this page.
 */
class ProfileController extends Controller
{
    /** Failed current-password attempts allowed per account and source inside the window. */
    private const PASSWORD_ATTEMPT_LIMIT = 5;

    private const PASSWORD_ATTEMPT_WINDOW_SECONDS = 900;

    public function __construct(
        private readonly AccountCredentialService $credentials,
        private readonly RecentAdminAuthentication $recentAuthentication,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $ldapIdentities = LdapIdentity::query()
            ->where('user_id', $user->id)
            ->orderBy('provider')
            ->get(['id', 'provider']);

        $ssoIdentities = UserThird::query()
            ->where('user_id', $user->id)
            ->orderBy('op')
            ->orderBy('id')
            ->get(['id', 'op', 'username', 'email', 'verified_email']);

        return view('me.profile.index', [
            'user' => $user,
            'ldapIdentities' => $ldapIdentities,
            'ssoIdentities' => $ssoIdentities,
            // A federated account has no local password to replace; the service refuses and the
            // page explains the same rule up front instead of offering a form that cannot work.
            'canChangePassword' => $ldapIdentities->isEmpty() && $ssoIdentities->isEmpty(),
        ]);
    }

    /**
     * Replace this account's own password.
     *
     * The current password is required, and the replacement invalidates every credential
     * derived from the old one — other browser sessions, RustDesk client tokens, API keys and
     * pending reset links (AccountCredentialService). The session making the change survives:
     * its credential marker is re-seeded below so the account is not signed out of the browser
     * it just used.
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $throttleKey = $this->throttleKey($user, $request);
        if (RateLimiter::tooManyAttempts($throttleKey, self::PASSWORD_ATTEMPT_LIMIT)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'current_password' => "Too many password attempts. Try again in {$seconds} seconds.",
            ]);
        }

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:'.AccountPasswordPolicy::MAX_LENGTH],
            'password' => ['required', 'confirmed', ...AccountPasswordPolicy::rules()],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            RateLimiter::hit($throttleKey, self::PASSWORD_ATTEMPT_WINDOW_SECONDS);

            throw ValidationException::withMessages([
                'current_password' => 'That is not your current password.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        $updated = $this->credentials->replacePassword($user, $data['password']);

        // The replacement bumped the credential version and deleted this account's database
        // sessions, so the marker this browser holds is now stale. Re-seed it for the current
        // session only: every other session stays signed out.
        $request->session()->put(EnsureCredentialVersion::SESSION_KEY, max(1, (int) $updated->credential_version));
        $request->session()->regenerate();
        $this->recentAuthentication->mark($request->session(), $updated);

        return redirect()
            ->route('me.index')
            ->with('status', 'Password changed. Other sessions and RustDesk clients were signed out.');
    }

    private function throttleKey(User $user, Request $request): string
    {
        return 'me-password:'.$user->getAuthIdentifier().'|'.$request->ip();
    }
}
