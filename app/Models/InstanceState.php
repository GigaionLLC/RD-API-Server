<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The single row holding this installation's sysinfo nonce (see App\Services\InstanceIdentity).
 *
 * @property int $id
 * @property string $nonce
 * @property string $boot_marker
 * @property Carbon|null $rotated_at
 */
#[Fillable(['id', 'nonce', 'boot_marker', 'rotated_at'])]
class InstanceState extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rotated_at' => 'datetime',
        ];
    }
}
