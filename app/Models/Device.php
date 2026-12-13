<?php

namespace App\Models;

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
 * @property Carbon|null $presets_applied_at
 * @property list<string>|null $strategy_managed_keys
 */
#[Fillable([
    'rustdesk_id', 'uuid', 'cpu', 'hostname', 'memory', 'os', 'username', 'version',
    'alias', 'user_id', 'group_id', 'device_group_id', 'strategy_id', 'is_online',
    'conns', 'last_online_at', 'online_until', 'last_online_ip', 'device_username', 'device_name',
    'note', 'approved',
])]
class Device extends Model
{
    use HasFactory;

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
