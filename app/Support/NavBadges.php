<?php

namespace App\Support;

use App\Models\Device;
use App\Models\User;
use App\Services\AdminScopeService;

/**
 * The small numbers the sidebar shows next to a page.
 *
 * Today that is the approval queue: an operator who has to open the page to discover that
 * three clients are waiting will not open it. The count is one aggregate query on devices,
 * scoped exactly like the page it links to, and only asked for when the signed-in user may
 * open that page — a delegate without `deploy.view` never pays for it and never sees it.
 */
final class NavBadges
{
    public static function pendingDevices(?User $user): int
    {
        if ($user === null || ! $user->hasPermission('deploy.view')) {
            return 0;
        }

        return app(AdminScopeService::class)
            ->scopeDevices(Device::query(), $user, 'deploy.view')
            ->where('approved', false)
            ->count();
    }
}
