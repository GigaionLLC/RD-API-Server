<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One browser-viewer session: the panel user who opened it and the id the browser presents as its
 * own peer id (see App\Services\WebClientSessions).
 */
#[Fillable(['user_id', 'viewer_id', 'target_peer_id', 'ip', 'user_agent'])]
class WebClientSession extends Model
{
    /**
     * Prefix of every viewer id this server mints.
     *
     * A RustDesk peer id is opaque to the protocol, so the prefix is free to be self-describing:
     * an operator looking at a device's connection list reads "wc-…" as "browser viewer", and a
     * minted id can never collide with a real device id (those are digits).
     */
    public const VIEWER_ID_PREFIX = 'wc-';

    /** How long a viewer id is treated as belonging to the session that minted it. */
    public const ATTRIBUTION_WINDOW_HOURS = 24;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
