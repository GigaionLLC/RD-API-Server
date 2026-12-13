<?php

namespace App\Services;

use App\Models\User;
use App\Models\WebClientSession;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Per-session identity for the browser viewer.
 *
 * The viewer is a RustDesk client running in a browser: it connects to hbbs itself and logs in to
 * the controlled device with a `my_id` / `my_name` pair. The controlled device then reports that
 * pair in its connection audit (`{"peer": [my_id, my_name]}`, `server/connection.rs:2036`), which is
 * the only place this server ever sees who connected.
 *
 * With one hard-coded id ("web-client") every browser session looked the same, so a connection log
 * could not say which operator opened a session. Each viewer document now mints its own id
 * (`wc-…`), stored here against the panel user, and the audit ingestion resolves it back
 * (App\Http\Controllers\Api\AuditController). The id carries no authority: it is a label that makes
 * an audit row attributable, and the controlled device is the one that reports it.
 */
class WebClientSessions
{
    /**
     * Start a session for the operator about to be handed a viewer document.
     *
     * One row per served document: reloading the frame is a new session with a new id, so a stale
     * page cannot inherit the attribution of the one before it.
     */
    public function start(User $actor, Request $request, ?string $targetPeerId): WebClientSession
    {
        return WebClientSession::create([
            'user_id' => $actor->getKey(),
            'viewer_id' => $this->mintViewerId(),
            'target_peer_id' => $targetPeerId === '' ? null : $targetPeerId,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);
    }

    /**
     * The session that presented this id, if any recent one did.
     *
     * The window is bounded: an id seen a week later is not evidence of anything, and leaving the
     * match open would let a re-used id rewrite the history of an old session.
     */
    public function resolve(?string $viewerId): ?WebClientSession
    {
        $viewerId = trim((string) $viewerId);
        if ($viewerId === '' || ! str_starts_with($viewerId, WebClientSession::VIEWER_ID_PREFIX)) {
            return null;
        }

        return WebClientSession::query()
            ->where('viewer_id', $viewerId)
            ->where('created_at', '>=', now()->subHours(WebClientSession::ATTRIBUTION_WINDOW_HOURS))
            ->first();
    }

    /**
     * A fresh, unguessable viewer id. 12 hex characters: long enough that a forged id cannot hit a
     * live session by accident, short enough to stay readable in a device's connection list.
     */
    private function mintViewerId(): string
    {
        return WebClientSession::VIEWER_ID_PREFIX.Str::lower(Str::random(12));
    }
}
