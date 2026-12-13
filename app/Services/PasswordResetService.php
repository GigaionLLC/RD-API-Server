<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Console password recovery by email.
 *
 * A request issues one random token per account, stores only its SHA-256 hash (so a leaked
 * database backup cannot be replayed against the console) and mails a *signed* link that carries
 * the token and the account id. The signature is what makes the link tamper-evident: editing
 * the account id to point at somebody else breaks it. The hash row is the authority on single
 * use and expiry — it is deleted when spent, and the reset that spends it replaces the password
 * through App\Services\AccountCredentialService, which bumps the credential version and drops
 * every session and client token derived from the old password.
 */
final class PasswordResetService
{
    /** How long a reset link stays usable, per the lane brief. */
    public const TTL_MINUTES = 30;

    private const TOKEN_BYTES = 48;

    public function __construct(private readonly AccountCredentialService $credentials) {}

    /**
     * Whether this account may recover a password by email: it must be allowed to sign in and
     * must be able to hold a local password at all (a linked LDAP/SSO identity cannot).
     */
    public function eligible(User $user): bool
    {
        return $user->isActive()
            && $this->credentials->supportsLocalPassword($user)
            && $this->emailFor($user) !== '';
    }

    /**
     * Issue a token for the account and email the signed link. A transport failure is logged and
     * swallowed: the caller shows one generic answer either way, so a mail outage is never a
     * probe for which accounts exist.
     */
    public function send(User $user): void
    {
        $email = $this->emailFor($user);
        if ($email === '' || ! $this->eligible($user)) {
            return;
        }

        $token = Str::random(self::TOKEN_BYTES);
        $this->store($email, $token);

        $url = URL::temporarySignedRoute('admin.password.reset', now()->addMinutes(self::TTL_MINUTES), [
            'account' => $user->getKey(),
            'token' => $token,
        ]);

        try {
            Mail::raw($this->message($user, $url), function ($message) use ($email): void {
                $message->to($email)->subject('Reset your RD-API-Server console password');
            });
        } catch (Throwable $exception) {
            Log::warning('Console password reset mail could not be sent', [
                'user_id' => $user->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Resolve the account a token belongs to, or null when the token is unknown, already spent,
     * expired, or issued for an account that is no longer allowed to reset.
     */
    public function resolve(int $account, string $token): ?User
    {
        if ($token === '' || $account <= 0) {
            return null;
        }

        $user = User::query()->find($account);
        if (! $user instanceof User || ! $this->eligible($user)) {
            return null;
        }

        $email = $this->emailFor($user);
        $row = DB::table($this->table())->where('email', $email)->first();
        if ($row === null) {
            return null;
        }

        $stored = $row->token;
        $createdAt = $row->created_at;
        if (! is_string($stored) || $stored === '' || ! is_scalar($createdAt)) {
            return null;
        }

        $issuedAt = strtotime((string) $createdAt);
        if ($issuedAt === false || $issuedAt + self::TTL_MINUTES * 60 < now()->getTimestamp()) {
            $this->forget($email);

            return null;
        }

        return hash_equals($stored, $this->hash($token)) ? $user : null;
    }

    /**
     * Spend the token and replace the password. Every existing session of the account becomes
     * invalid because the credential version moves forward.
     */
    public function reset(User $user, string $password): User
    {
        $updated = $this->credentials->replacePassword($user, $password);
        $this->forget($this->emailFor($user));

        return $updated;
    }

    private function store(string $email, string $token): void
    {
        DB::transaction(function () use ($email, $token): void {
            // One outstanding link per mailbox: issuing a new one retires the previous link.
            DB::table($this->table())->where('email', $email)->delete();
            DB::table($this->table())->insert([
                'email' => $email,
                'token' => $this->hash($token),
                'created_at' => now(),
            ]);
        });
    }

    private function forget(string $email): void
    {
        if ($email === '') {
            return;
        }

        DB::table($this->table())->where('email', $email)->delete();
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private function emailFor(User $user): string
    {
        return Str::lower(trim((string) $user->email));
    }

    private function table(): string
    {
        $broker = (string) config('auth.defaults.passwords', 'users');

        return (string) config("auth.passwords.{$broker}.table", 'password_reset_tokens');
    }

    private function message(User $user, string $url): string
    {
        $name = trim((string) $user->display_name) !== '' ? (string) $user->display_name : (string) $user->username;
        $minutes = self::TTL_MINUTES;

        return "Hello {$name},\n\n"
            ."Someone asked to reset the password for your RD-API-Server console account.\n\n"
            ."Open this link to choose a new password (valid for {$minutes} minutes, one use only):\n\n"
            ."{$url}\n\n"
            ."The link stops working as soon as it is used, and signing in with the new password ends every other session.\n\n"
            ."If you did not ask for this, ignore this message: the current password stays active.\n";
    }
}
