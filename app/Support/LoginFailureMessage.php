<?php

namespace App\Support;

/**
 * Turns the sign-in error a controller put in the session into what the login page shows: a
 * headline, one sentence saying what went wrong, and one sentence saying what to do next.
 *
 * Two things are deliberate here.
 *
 * The wording never confirms that an account exists. "Invalid username or password", "This
 * account is disabled", "Account not verified" and "This account is not an administrator" are
 * all told apart by nothing but the account behind the username, so showing them verbatim would
 * let anyone with a list of usernames enumerate the valid, disabled, and unverified ones. Only
 * a wrong password and a rate limit are repeated; every other failure falls back to one generic
 * sentence plus the advice to ask an administrator, which is the truth for all of them.
 *
 * The reason is quoted from the controller, not from a provider. A controller that reached an
 * identity provider already decided what is safe to say and logged the detail; this class does
 * not invent a reason and never renders a provider's own error text.
 */
class LoginFailureMessage
{
    /**
     * Is this one of the framework's own form messages ("The password field is required.")?
     *
     * The login form has two required fields, so the only other thing that can land in the bag is
     * a validation message. Those are safe to show next to the field and mean something different
     * from a rejected sign-in, so the page renders them inline instead of in the failure callout.
     */
    public static function isFieldValidation(?string $reason): bool
    {
        return preg_match('/^The (username|password) field /', trim((string) $reason)) === 1;
    }

    /**
     * Describe a sign-in failure for display on the login page.
     *
     * @return array{title: string, detail: string, next: string}
     */
    public static function describe(?string $reason): array
    {
        $reason = trim((string) $reason);
        $haystack = strtolower($reason);

        // The throttle message is the one failure worth repeating word for word: it names the
        // wait, and it is the same for every username, so it tells an attacker nothing.
        if (str_contains($haystack, 'too many login attempts')) {
            return [
                'title' => 'Too many attempts.',
                'detail' => $reason === '' ? 'Too many sign-in attempts.' : $reason,
                'next' => 'Wait for the time shown, then try again. If you did not expect this, tell an administrator: the sign-in log records where the attempts came from.',
            ];
        }

        // SSO failures already avoid naming provider internals in the controller; repeating them
        // is safe because they say what happened on this server, not which accounts exist.
        if (str_contains($haystack, 'sso')
            || str_contains($haystack, 'provider')
            || str_contains($haystack, 'linked to that identity')) {
            return [
                'title' => 'Sign-in failed.',
                'detail' => $reason === '' ? 'Single sign-on did not complete.' : $reason,
                'next' => 'Try again, or sign in with a username and password if this account has one. If it keeps failing, an administrator can find the provider\'s own error in the server log.',
            ];
        }

        // Everything else — wrong password, disabled account, unverified address, missing console
        // permission, SSO-only account — reads the same. The advice covers each of them without
        // saying which one applies.
        return [
            'title' => 'Sign-in failed.',
            'detail' => 'Wrong username or password.',
            'next' => 'Check both fields and try again: passwords are case-sensitive, and caps lock being on is the usual culprit. If you are certain they are right, ask an administrator to check that this account exists and may sign in.',
        ];
    }
}
