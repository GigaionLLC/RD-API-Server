<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a device's identity (uuid), or one refused attempt to change it.
 *
 * Written by App\Services\DeviceIdentity whenever a heartbeat or sysinfo upload arrives with a
 * different uuid than the stored one, and by the administrator's "Reset device identity" action.
 * The rows are the audit trail for a decision that otherwise only shows up as a device that
 * stopped reporting.
 */
#[Fillable([
    'device_id', 'rustdesk_id', 'old_uuid', 'new_uuid', 'reason', 'source', 'actor_user_id', 'ip',
])]
class DeviceIdentityChange extends Model
{
    use HasFactory;

    /** A new uuid was accepted for a device with no owner or with the owner's token. */
    public const REASON_REBIND = 'rebind';

    /** An administrator opened a window for the next upload to rebind the device. */
    public const REASON_ADMIN_RESET = 'admin_reset';

    /** A new uuid was refused: the device is owned and nothing proved the caller may take it. */
    public const REASON_REFUSED = 'refused';

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
