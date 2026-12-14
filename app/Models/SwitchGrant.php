<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One `POST /api/switch-grant` attempt and the decision reached (App\Services\SwitchGrant).
 *
 * The endpoint is a RustDesk 1.5.0+ Pro feature: a device asks its API server to accept a
 * "switch sides" grant, signed with the device's own ed25519 key. This server does not implement
 * the hbbs side of it, so the row is the audit trail of what was asked and what was provable.
 */
#[Fillable([
    'device_id', 'rustdesk_id', 'result', 'verifier_hash', 'request_timestamp', 'signature_valid', 'ip',
])]
class SwitchGrant extends Model
{
    use HasFactory;

    /** The signature verified against the device key received at deploy. */
    public const RESULT_ACCEPTED = 'accepted';

    /** No device key on file (the device enrolled before keys were stored), so nothing to verify. */
    public const RESULT_UNVERIFIED = 'unverified';

    /** A device key exists and the signature does not match the signed message. */
    public const RESULT_SIGNATURE_INVALID = 'signature_invalid';

    /** The timestamp is outside the accepted skew window; the client re-signs with `server_time`. */
    public const RESULT_TIMESTAMP_OUT_OF_WINDOW = 'timestamp_out_of_window';

    /** No device with that RustDesk id exists here. */
    public const RESULT_UNKNOWN_DEVICE = 'unknown_device';

    /** The body did not carry a usable id / verifier / timestamp / signature at all. */
    public const RESULT_INVALID_REQUEST = 'invalid_request';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'request_timestamp' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
