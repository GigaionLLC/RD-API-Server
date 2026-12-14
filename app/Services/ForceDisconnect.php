<?php

namespace App\Services;

use App\Models\AuditConn;
use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The force-disconnect queue, in one place.
 *
 * A RustDesk client cannot be told "drop this session" over HTTP: the server queues connection ids
 * per controlled device and hands them back in the heartbeat response (`disconnect: [ids]`), which
 * the client honours by closing those connections (`sync.rs:255`). The queue therefore lives in the
 * cache, is delivered once, and expires if the device never checks in.
 *
 * The ids have to come from somewhere: the only record of which connections are open is the audit
 * stream (an `action: new` row with no later `action: close` for the same device and connection).
 * Device-wide disconnect means exactly those live ids.
 */
class ForceDisconnect
{
    /** How long a queued disconnect waits for the device's next heartbeat. */
    public const TTL_MINUTES = 5;

    /** How many live ids are queued per device in one call, so a heartbeat stays a sane size. */
    private const MAX_IDS = 200;

    /**
     * Queue the given connection ids for a device. Returns how many are now queued.
     *
     * @param  list<int>  $connIds
     */
    public function queue(string $peerId, array $connIds): int
    {
        $connIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $connIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($connIds === [] || $peerId === '') {
            return 0;
        }

        $key = $this->cacheKey($peerId);
        $queued = (array) Cache::get($key, []);
        $merged = array_values(array_unique(array_merge(
            array_map(static fn ($id): int => (int) $id, $queued),
            $connIds,
        )));

        Cache::put($key, array_slice($merged, 0, self::MAX_IDS), now()->addMinutes(self::TTL_MINUTES));

        return count($connIds);
    }

    /**
     * The connection ids a device still has open, newest first, capped.
     *
     * @return list<int>
     */
    public function liveConnIds(string $peerId): array
    {
        return AuditConn::query()
            ->where('peer_id', $peerId)
            ->where('action', AuditConn::ACTION_NEW)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('audit_conns as c2')
                    ->whereColumn('c2.peer_id', 'audit_conns.peer_id')
                    ->whereColumn('c2.conn_id', 'audit_conns.conn_id')
                    ->where('c2.action', AuditConn::ACTION_CLOSE)
                    ->whereColumn('c2.id', '>', 'audit_conns.id');
            })
            ->orderByDesc('id')
            ->limit(self::MAX_IDS)
            ->pluck('conn_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Disconnect every connection this device has open. Returns how many ids were queued (0 when
     * the server has no record of an open connection, which is the usual case for an idle device).
     */
    public function disconnectDevice(Device $device): int
    {
        return $this->queue((string) $device->rustdesk_id, $this->liveConnIds((string) $device->rustdesk_id));
    }

    private function cacheKey(string $peerId): string
    {
        return 'rd:disconnect:'.$peerId;
    }
}
