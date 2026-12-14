<?php

namespace App\Models;

use App\Support\ClientVersion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A RustDesk client device (peer) known to this server.
 *
 * `presets_applied_at` is set on the first accepted `/api/sysinfo` upload; device-supplied
 * OPTION_PRESET_* values are honoured only before then (see SystemController::sysinfo).
 *
 * `strategy_managed_keys` lists the option keys earlier strategy pushes set on the client, so a
 * later push can clear the ones the effective strategy no longer sets (StrategyService). Null
 * means "not tracked yet" (a device from before the column existed).
 *
 * `version_sort` is the reported client version in a comparable form, maintained on every save
 * so the device list can filter an outdated client in SQL (App\Support\ClientVersion).
 *
 * `identity_reset_at` marks an administrator's "Reset device identity": the next heartbeat or
 * sysinfo that arrives with a different uuid may rebind the device (App\Services\DeviceIdentity).
 *
 * @property Carbon|null $presets_applied_at
 * @property list<string>|null $strategy_managed_keys
 * @property Carbon|null $identity_reset_at
 * @property int|null $version_sort
 * @property string|null $device_pk
 */
#[Fillable([
    'rustdesk_id', 'uuid', 'cpu', 'hostname', 'memory', 'os', 'username', 'version',
    'alias', 'user_id', 'group_id', 'device_group_id', 'strategy_id', 'is_online',
    'conns', 'last_online_at', 'online_until', 'last_online_ip', 'device_username', 'device_name',
    'note', 'approved', 'device_pk',
])]
class Device extends Model
{
    use HasFactory;

    /**
     * Keep the sortable version in step with whatever code last wrote `version` — the sysinfo
     * endpoint, a CLI assignment, a seeder or a test — so the two can never disagree.
     */
    protected static function booted(): void
    {
        static::saving(function (Device $device): void {
            $device->version_sort = ClientVersion::sortKey(
                is_string($device->version) ? $device->version : null
            );
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_online' => 'boolean',
            'conns' => 'integer',
            'last_online_at' => 'datetime',
            'online_until' => 'datetime',
            'approved' => 'boolean',
            'presets_applied_at' => 'datetime',
            'strategy_managed_keys' => 'array',
            'identity_reset_at' => 'datetime',
            'version_sort' => 'integer',
        ];
    }

    /**
     * Whether the version this device reported is older than the supported floor.
     *
     * Advisory only: an outdated client still heartbeats, logs in and receives its strategy. The
     * console badges it so an administrator can finish an upgrade rather than discover a missing
     * feature on the device.
     */
    public function clientVersionBelowFloor(): bool
    {
        return $this->version_sort !== null
            && $this->version_sort < ClientVersion::floorKey();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<DeviceGroup, $this>
     */
    public function deviceGroup(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class);
    }

    /**
     * @return BelongsTo<Strategy, $this>
     */
    public function strategy(): BelongsTo
    {
        return $this->belongsTo(Strategy::class);
    }
}
