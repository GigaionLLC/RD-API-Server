<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An audit record of a connection event between peers.
 *
 * primary_auth / two_factor / conn_audit_ref are the RustDesk 1.4.9 additions (PR #15456,
 * #15407): how the incoming session authenticated and an opaque token attributing it to the
 * controlling user. All three are optional and left null for pre-1.4.9 clients / close events.
 */
#[Fillable([
    'guid', 'action', 'conn_id', 'peer_id', 'from_peer', 'from_name', 'ip', 'session_id',
    'type', 'primary_auth', 'two_factor', 'conn_audit_ref', 'uuid', 'client_nonce', 'closed_at',
    'note', 'web_client_session_id',
])]
class AuditConn extends Model
{
    use HasFactory;

    public const ACTION_NEW = 'new';

    public const ACTION_CLOSE = 'close';

    /**
     * The browser-viewer session that started this connection, when the controlled device reported
     * a viewer id (App\Services\WebClientSessions). Null for installed clients and for rows written
     * before attribution existed.
     *
     * @return BelongsTo<WebClientSession, $this>
     */
    public function webClientSession(): BelongsTo
    {
        return $this->belongsTo(WebClientSession::class);
    }

    /**
     * The panel user behind a browser-viewer connection, or null for an ordinary client.
     */
    public function browserOperator(): ?User
    {
        return $this->webClientSession?->user;
    }

    /**
     * First-factor method the controller used against the controlled device.
     * Mirrors the RustDesk client's ConnAuditPrimaryAuth enum (PR #15456); code 0/None is
     * omitted from the wire payload, so it never reaches us.
     *
     * @var array<int, string>
     */
    public const PRIMARY_AUTH = [
        1 => 'Click-approved',
        2 => 'One-time password',
        3 => 'Permanent password',
        4 => 'Switch sides',
    ];

    /**
     * Second-factor method (ConnAuditTwoFactor, PR #15456). 0/None is omitted on the wire.
     *
     * @var array<int, string>
     */
    public const TWO_FACTOR = [
        1 => 'TOTP',
        2 => 'Trusted device',
    ];

    /**
     * The RustDesk connection type carried on a "new" event (`type` column).
     *
     * Lives here rather than in the view because the live-session page and its polled refresh
     * both render it, and two copies of a wire enum is how a table starts describing a session
     * two different ways.
     *
     * @var array<int, string>
     */
    public const CONNECTION_TYPES = [
        0 => 'Remote Desktop',
        1 => 'File Transfer',
        2 => 'Port Transfer',
        3 => 'View Camera',
        4 => 'Terminal',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'conn_id' => 'integer',
            'type' => 'integer',
            'primary_auth' => 'integer',
            'two_factor' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * Human-readable label for the primary auth method, or '' when unknown/absent.
     */
    public function primaryAuthLabel(): string
    {
        return self::PRIMARY_AUTH[$this->primary_auth] ?? '';
    }

    /**
     * Human-readable label for the second factor, or '' when unknown/absent.
     */
    public function twoFactorLabel(): string
    {
        return self::TWO_FACTOR[$this->two_factor] ?? '';
    }

    /**
     * Combined auth story, e.g. "Permanent password + TOTP", or '' when no auth was recorded
     * (pre-1.4.9 clients, close events, or a plain click-through that sent nothing).
     */
    public function authSummary(): string
    {
        return implode(' + ', array_filter([$this->primaryAuthLabel(), $this->twoFactorLabel()]));
    }
}
