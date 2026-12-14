<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line in a public install link's history: it was created, revoked, or opened.
 *
 * A view is written with a null `user_id`, because a share link exists precisely for people who
 * have no account here. `install_share_events` is pruned by `audit:prune` with the rest of the
 * audit feeds.
 *
 * @property int $id
 * @property int|null $install_share_link_id
 * @property string $event
 * @property int|null $user_id
 * @property string|null $ip
 * @property Carbon|null $created_at
 */
#[Fillable(['install_share_link_id', 'event', 'user_id', 'ip'])]
class InstallShareEvent extends Model
{
    public const CREATED = 'created';

    public const REVOKED = 'revoked';

    public const VIEWED = 'viewed';

    /**
     * @return BelongsTo<InstallShareLink, $this>
     */
    public function link(): BelongsTo
    {
        return $this->belongsTo(InstallShareLink::class, 'install_share_link_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
