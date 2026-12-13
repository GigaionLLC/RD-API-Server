<?php

namespace App\Support;

use App\Models\Device;
use App\Services\DeviceOnlineStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * The device list's search box and status filter, as one reusable query fragment.
 *
 * Shared by the list, its CSV export, and the bulk actions (assign, disconnect, delete) because
 * "select all N matching this filter" has to mean the same set in each of them. A bulk action that
 * filtered differently from the list would act on devices the operator never saw.
 */
final class DeviceFilter
{
    /**
     * @param  Builder<Device>  $query  A query already narrowed by AdminScopeService.
     * @return Builder<Device>
     */
    public static function apply(Builder $query, string $q, ?string $status): Builder
    {
        // is_online is derived from last_online_at, so refresh it before filtering on it.
        DeviceOnlineStatus::sweep();

        return $query
            ->when($q !== '', fn (Builder $filtered) => $filtered->where(fn (Builder $search) => $search
                ->where('rustdesk_id', 'like', "%{$q}%")
                ->orWhere('hostname', 'like', "%{$q}%")
                ->orWhere('alias', 'like', "%{$q}%")))
            ->when($status === 'online', fn (Builder $filtered) => $filtered->where('is_online', true))
            ->when($status === 'offline', fn (Builder $filtered) => $filtered->where('is_online', false))
            // Advisory only: "reported a client older than the supported floor". A device that has
            // never uploaded its sysinfo has no version and is not counted as outdated.
            ->when($status === 'client_old', fn (Builder $filtered) => $filtered
                ->whereNotNull('version_sort')
                ->where('version_sort', '<', ClientVersion::floorKey()));
    }
}
