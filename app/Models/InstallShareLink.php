<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A link that shows this server's install instructions to someone without an account.
 *
 * Only the SHA-256 digest of the token is stored; `token` is a write-only convenience attribute
 * that keeps the plaintext on the issuing instance so the console can show it once (the same
 * arrangement DeployToken uses).
 *
 * @property int $id
 * @property string $token_hash
 * @property string|null $label
 * @property int|null $created_by
 * @property Carbon $expires_at
 * @property int|null $max_views
 * @property int $views
 * @property Carbon|null $revoked_at
 * @property Carbon|null $last_viewed_at
 * @property Carbon|null $created_at
 */
#[Fillable(['label', 'created_by', 'expires_at', 'max_views'])]
#[Hidden(['token_hash'])]
class InstallShareLink extends Model
{
    /** The `system_settings` key holding the server-wide switch (default off). */
    public const SETTING_ENABLED = 'install_share.enabled';

    /** Token length: 32 random bytes, shown as 64 hexadecimal characters. */
    public const TOKEN_BYTES = 32;

    /** The longest and shortest lifetime the console offers, in hours. */
    public const MIN_LIFETIME_HOURS = 1;

    public const MAX_LIFETIME_HOURS = 720; // 30 days

    /** The plaintext value set on this instance (never persisted; null once reloaded). */
    private ?string $plainToken = null;

    /**
     * The digest a presented token is looked up by.
     */
    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * A fresh token: 32 bytes from the CSPRNG, rendered as hex so it is URL-safe without padding.
     */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(self::TOKEN_BYTES));
    }

    /**
     * Writing `token` stores only the digest and keeps the plaintext on this instance; reading it
     * returns that plaintext once, and null for a row loaded from the database.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function token(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->plainToken,
            set: function (?string $value): array {
                $this->plainToken = $value;

                return ['token_hash' => $value === null ? null : self::hashToken($value)];
            },
        )->withoutObjectCaching();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'max_views' => 'integer',
            'views' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<InstallShareEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(InstallShareEvent::class);
    }

    /**
     * Links that are still usable: not revoked and not past their deadline.
     *
     * @param  Builder<InstallShareLink>  $query
     * @return Builder<InstallShareLink>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /** Whether every view the link allows has been used. */
    public function isExhausted(): bool
    {
        return $this->max_views !== null && $this->views >= $this->max_views;
    }

    public function isUsable(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired() && ! $this->isExhausted();
    }

    /** The state word the console shows, so the page and the tests agree on it. */
    public function state(): string
    {
        return match (true) {
            $this->isRevoked() => 'revoked',
            $this->isExpired() => 'expired',
            $this->isExhausted() => 'used up',
            default => 'active',
        };
    }
}
