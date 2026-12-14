<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One console or client sign-in attempt, successful or not (written by
 * App\Services\LoginAttemptRecorder). The password is never stored.
 */
#[Fillable([
    'user_id', 'type', 'status', 'method', 'username', 'failure_reason', 'client', 'device_id',
    'uuid', 'ip', 'user_agent', 'platform', 'auth_token_id',
])]
class LoginLog extends Model
{
    use HasFactory;

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILURE = 'failure';

    /** `client` value for the admin console; client API rows carry the device type instead. */
    public const CLIENT_CONSOLE = 'webadmin';

    public const CLIENT_API = 'client';

    /** `type` keeps the original account/oauth split; `method` says how the attempt was made. */
    public const TYPE_ACCOUNT = 'account';

    public const TYPE_OAUTH = 'oauth';

    public const METHOD_PASSWORD = 'password';

    public const METHOD_LDAP = 'ldap';

    public const METHOD_SSO = 'sso';

    public const METHOD_TOTP = 'totp';

    public const METHOD_EMAIL_CODE = 'email_code';

    /** A WebAuthn assertion: passwordless sign-in, or the second factor after a password. */
    public const METHOD_PASSKEY = 'passkey';

    /** A completed console password reset (recovery by email), recorded as a credential event. */
    public const METHOD_PASSWORD_RESET = 'password_reset';

    public function succeeded(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
