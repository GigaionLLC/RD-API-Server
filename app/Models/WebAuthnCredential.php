<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A passkey (WebAuthn credential) registered by an account for console sign-in.
 *
 * Only the public half of the credential is stored: the private key never leaves the
 * authenticator, which is what makes a passkey resistant to server-side compromise.
 *
 * @property int $user_id
 * @property string $credential_id
 * @property string $public_key
 * @property string $user_handle
 * @property string $name
 * @property string $attestation_type
 * @property string $aaguid
 * @property string $transports
 * @property int $sign_count
 * @property bool|null $backup_eligible
 * @property bool|null $backup_status
 * @property bool|null $uv_initialized
 * @property Carbon|null $last_used_at
 */
#[Fillable([
    'user_id', 'credential_id', 'public_key', 'user_handle', 'name', 'attestation_type', 'aaguid',
    'transports', 'sign_count', 'backup_eligible', 'backup_status', 'uv_initialized', 'last_used_at',
])]
#[Hidden(['public_key', 'user_handle'])]
class WebAuthnCredential extends Model
{
    /** Longest name an operator may give a passkey in the console. */
    public const NAME_MAX_LENGTH = 60;

    /**
     * Eloquent would pluralise the class name at the "A" (web_authn_credentials); the migration
     * and the docs use one word, so the table is stated explicitly.
     *
     * @var string
     */
    protected $table = 'webauthn_credentials';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'backup_eligible' => 'boolean',
            'backup_status' => 'boolean',
            'uv_initialized' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Transports reported by the browser at registration, as a list.
     *
     * @return list<string>
     */
    public function transportList(): array
    {
        return array_values(array_filter(explode(',', $this->transports)));
    }
}
