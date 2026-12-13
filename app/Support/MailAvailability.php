<?php

namespace App\Support;

/**
 * Whether this deployment can actually deliver mail.
 *
 * Password recovery by email is only offered when a real transport is configured. The `log`,
 * `array` and `null` mailers are local-development stand-ins: sending through them succeeds
 * while the message never leaves the server, so a "we emailed you a link" page would be a lie
 * and the operator has no way to tell.
 */
final class MailAvailability
{
    /** Mail transports that never deliver to a real mailbox. */
    private const NON_DELIVERING = ['', 'log', 'array', 'null'];

    public static function configured(): bool
    {
        $mailer = strtolower(trim((string) config('mail.default')));

        return ! in_array($mailer, self::NON_DELIVERING, true);
    }
}
