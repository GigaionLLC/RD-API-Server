<?php

namespace App\Support;

use App\Models\Device;
use App\Services\DeviceOnlineStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The device list's filters, as one reusable query fragment.
 *
 * Shared by the list, its CSV export, and the bulk actions (assign, disconnect, delete) because
 * "select all N matching this filter" has to mean the same set in each of them. A bulk action that
 * filtered differently from the list would act on devices the operator never saw.
 *
 * Everything here arrives from the URL (or the equivalent body of a bulk POST), so nothing is
 * trusted: an unknown `seen` bucket, a non-numeric id or an oversized string is dropped rather than
 * passed to the query. A dropped value means the list is broader than the URL claims, never
 * narrower — except that the toolbar's own values are whitelisted against the fleet in
 * `DeviceController::whitelistValues()` so a filter cannot be applied without an option showing it.
 */
final class DeviceFilter
{
    /** Hours back from now for each last-seen bucket; `older` is the opposite comparison. */
    public const SEEN_HOURS = ['1h' => 1, '24h' => 24, '7d' => 168, '30d' => 720];

    /** Status values the toolbar can offer. `client_old` is the advisory client floor. */
    public const STATUSES = ['online', 'offline', 'client_old'];

    /**
     * The filters a request carries, each one whitelisted.
     *
     * @return array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}
     */
    public static function fromRequest(Request $request): array
    {
        // `input()` rather than `query()`: the list reads them from the URL, and the bulk
        // "all matching" POST carries the same names in the body.
        $status = $request->input('status');
        $seen = $request->input('seen');

        return [
            'q' => Str::limit(trim((string) $request->input('q', '')), 100, ''),
            'status' => is_string($status) && in_array($status, self::STATUSES, true) ? $status : '',
            'owner' => self::positiveInt($request->input('owner')),
            'group' => self::positiveInt($request->input('group')),
            'os' => self::filterText($request->input('os')),
            'version' => self::filterText($request->input('version')),
            'seen' => is_string($seen) && (array_key_exists($seen, self::SEEN_HOURS) || $seen === 'older') ? $seen : '',
        ];
    }

    /**
     * @param  Builder<Device>  $query  A query already narrowed by AdminScopeService.
     * @param  array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}  $filters
     * @return Builder<Device>
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        // is_online is derived from last_online_at, so refresh it before filtering on it.
        DeviceOnlineStatus::sweep();

        $q = $filters['q'];
        $status = $filters['status'];
        $seen = $filters['seen'];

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
                ->where('version_sort', '<', ClientVersion::floorKey()))
            ->when($filters['owner'] !== null, fn (Builder $filtered) => $filtered->where('user_id', $filters['owner']))
            ->when($filters['group'] !== null, fn (Builder $filtered) => $filtered->where('device_group_id', $filters['group']))
            ->when($filters['os'] !== '', fn (Builder $filtered) => $filtered->where('os', $filters['os']))
            ->when($filters['version'] !== '', fn (Builder $filtered) => $filtered->where('version', $filters['version']))
            ->when($seen !== '' && $seen !== 'older', fn (Builder $filtered) => $filtered
                ->where('last_online_at', '>=', now()->subHours(self::SEEN_HOURS[$seen])))
            ->when($seen === 'older', fn (Builder $filtered) => $filtered->where(fn (Builder $older) => $older
                ->whereNull('last_online_at')
                ->orWhere('last_online_at', '<', now()->subDays(30))));
    }

    /**
     * @param  array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}  $filters
     */
    public static function isFiltered(array $filters): bool
    {
        return $filters['q'] !== ''
            || $filters['status'] !== ''
            || $filters['owner'] !== null
            || $filters['group'] !== null
            || $filters['os'] !== ''
            || $filters['version'] !== ''
            || $filters['seen'] !== '';
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = (string) $value;
        if ($value === '' || ! ctype_digit($value)) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    private static function filterText(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        // A filter value is echoed back into the form, so control characters and an
        // unbounded length are cut here rather than trusted to the view.
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);

        return Str::limit(trim($value), 60, '');
    }
}
