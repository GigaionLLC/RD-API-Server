<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ExportsCsv;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Services\AdminScopeService;
use App\Services\DeviceOnlineStatus;
use App\Support\DevicePolicyOrigin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Device (peer) management: list, edit assignment/approval, delete, and CSV export.
 */
class DeviceController extends Controller
{
    use ExportsCsv;

    /**
     * Last-seen buckets the toolbar offers. Every key is also a URL value, so the list a
     * filter produces can be linked, bookmarked and exported as it stands.
     *
     * @var array<string, string>
     */
    public const SEEN_OPTIONS = [
        '1h' => 'Last hour',
        '24h' => 'Last 24 hours',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'older' => '30 days or more ago',
    ];

    /** Hours back from now for each bucket; `older` is the opposite comparison. */
    private const SEEN_HOURS = ['1h' => 1, '24h' => 24, '7d' => 168, '30d' => 720];

    public function __construct(private readonly AdminScopeService $scope) {}

    public function index(Request $request): View
    {
        $actor = $request->user();

        // The two filters whose values come from the fleet itself. Taken through the same scope
        // as the list, so a filter cannot reveal a value from a device the operator may not see,
        // and capped: a fleet has a handful of systems, not thousands. They double as the
        // whitelist for their own filter — the toolbar can only offer these, so anything else in
        // the URL is dropped rather than silently producing an empty list.
        $osOptions = $this->distinctValues($actor, 'os');
        $versionOptions = $this->distinctValues($actor, 'version');

        $filters = $this->whitelistValues(
            $this->filters($request),
            $osOptions,
            $versionOptions,
        );

        $devices = $this->devicesQuery($actor, 'devices.view', $filters)
            ->with('user:id,username')
            ->paginate(20)
            ->appends($request->query());

        // Targets for the bulk-assign bar. The owner picker is a searchable combobox rather
        // than a select, so no user list is fetched here — it used to be, for every page
        // load, and nothing rendered it.
        $deviceGroups = $this->scope->scopeDeviceGroups(DeviceGroup::query(), $actor, 'devices.edit')
            ->orderBy('name')->get(['id', 'name']);
        $strategies = $this->scope->scopeStrategies(Strategy::query(), $actor, 'devices.edit')
            ->orderBy('name')->get(['id', 'name']);

        $policyOrigin = new DevicePolicyOrigin($devices->getCollection());

        // One batched presence query for the page, when it is enabled — see
        // DeviceOnlineStatus::statuses(). The Online/Offline *filter* stays heartbeat-based:
        // presence is answered per requested peer, so filtering a fleet by it would mean
        // querying every device in the deployment on every page load.
        $onlineStatus = DeviceOnlineStatus::statuses($devices->getCollection());

        $ownerName = $filters['owner'] !== null
            ? User::whereKey($filters['owner'])->value('username')
            : null;

        return view('admin.devices.index', [
            'devices' => $devices,
            'filters' => $filters,
            'q' => $filters['q'],
            'status' => $filters['status'],
            'filtered' => $this->hasFilters($filters),
            'seenOptions' => self::SEEN_OPTIONS,
            'osOptions' => $osOptions,
            'versionOptions' => $versionOptions,
            'ownerName' => is_string($ownerName) ? $ownerName : null,
            'policyOrigin' => $policyOrigin,
            'onlineStatus' => $onlineStatus,
            'deviceGroups' => $deviceGroups,
            'strategies' => $strategies,
        ]);
    }

    /**
     * CSV export of the device inventory, honouring the current filters.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->devicesQuery($request->user(), 'devices.view', $this->filters($request))
            ->with('user:id,username');

        return $this->streamCsv('devices', [
            'id', 'alias', 'hostname', 'os', 'version', 'owner', 'online', 'last_online_at', 'last_online_ip',
        ], $query, fn (Device $d): array => [
            $d->rustdesk_id, $d->alias, $d->hostname, $d->os, $d->version,
            $d->user->username ?? '', $d->is_online ? 'yes' : 'no',
            (string) $d->last_online_at, $d->last_online_ip,
        ]);
    }

    /**
     * The filters a list request carries, each one whitelisted.
     *
     * Everything here arrives from the URL, so nothing is trusted: an unknown `seen` bucket,
     * a non-numeric id or an oversized string is dropped rather than passed to the query.
     * A dropped value means the list is broader than the URL claims, never narrower.
     *
     * @return array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}
     */
    private function filters(Request $request): array
    {
        // `input()` rather than `query()`: the list reads them from the URL, and the bulk
        // "all matching" POST carries the same names in the body.
        $status = $request->input('status');
        $seen = $request->input('seen');

        return [
            'q' => Str::limit(trim((string) $request->input('q', '')), 100, ''),
            'status' => is_string($status) && in_array($status, ['online', 'offline'], true) ? $status : '',
            'owner' => $this->positiveInt($request->input('owner')),
            'group' => $this->positiveInt($request->input('group')),
            'os' => $this->filterText($request->input('os')),
            'version' => $this->filterText($request->input('version')),
            'seen' => is_string($seen) && array_key_exists($seen, self::SEEN_OPTIONS) ? $seen : '',
        ];
    }

    /**
     * Drop an OS or client-version value the toolbar could not have offered.
     *
     * Both are selects built from what the fleet reports, so a value outside that set has no
     * option to show and would leave the toolbar reading "Any OS" above a list that is filtered
     * by something invisible. Dropping it keeps the two in step.
     *
     * @param  array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}  $filters
     * @param  list<string>  $osOptions
     * @param  list<string>  $versionOptions
     * @return array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}
     */
    private function whitelistValues(array $filters, array $osOptions, array $versionOptions): array
    {
        if ($filters['os'] !== '' && ! in_array($filters['os'], $osOptions, true)) {
            $filters['os'] = '';
        }
        if ($filters['version'] !== '' && ! in_array($filters['version'], $versionOptions, true)) {
            $filters['version'] = '';
        }

        return $filters;
    }

    /**
     * @param  array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}  $filters
     */
    private function hasFilters(array $filters): bool
    {
        return $filters['q'] !== ''
            || $filters['status'] !== ''
            || $filters['owner'] !== null
            || $filters['group'] !== null
            || $filters['os'] !== ''
            || $filters['version'] !== ''
            || $filters['seen'] !== '';
    }

    private function positiveInt(mixed $value): ?int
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

    private function filterText(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        // A filter value is echoed back into the form, so control characters and an
        // unbounded length are cut here rather than trusted to the view.
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);

        return Str::limit(trim($value), 60, '');
    }

    /**
     * Distinct values of one column, from the devices this user may see.
     *
     * @return list<string>
     */
    private function distinctValues(User $actor, string $column): array
    {
        return $this->scope->scopeDevices(Device::query(), $actor, 'devices.view')
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->limit(50)
            ->pluck($column)
            ->map(fn ($value): string => (string) $value)
            ->values()
            ->all();
    }

    /**
     * @param  array{q: string, status: string, owner: int|null, group: int|null, os: string, version: string, seen: string}  $filters
     * @return Builder<Device>
     */
    private function devicesQuery(User $actor, string $permission, array $filters): Builder
    {
        DeviceOnlineStatus::sweep();

        $seen = $filters['seen'];

        return $this->scope->scopeDevices(Device::query(), $actor, $permission)
            ->when($filters['q'] !== '', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->where('rustdesk_id', 'like', "%{$filters['q']}%")
                ->orWhere('hostname', 'like', "%{$filters['q']}%")
                ->orWhere('alias', 'like', "%{$filters['q']}%")))
            ->when($filters['status'] === 'online', fn (Builder $query) => $query->where('is_online', true))
            ->when($filters['status'] === 'offline', fn (Builder $query) => $query->where('is_online', false))
            ->when($filters['owner'] !== null, fn (Builder $query) => $query->where('user_id', $filters['owner']))
            ->when($filters['group'] !== null, fn (Builder $query) => $query->where('device_group_id', $filters['group']))
            ->when($filters['os'] !== '', fn (Builder $query) => $query->where('os', $filters['os']))
            ->when($filters['version'] !== '', fn (Builder $query) => $query->where('version', $filters['version']))
            ->when($seen !== '' && $seen !== 'older', fn (Builder $query) => $query
                ->where('last_online_at', '>=', now()->subHours(self::SEEN_HOURS[$seen])))
            ->when($seen === 'older', fn (Builder $query) => $query->where(fn (Builder $w) => $w
                ->whereNull('last_online_at')
                ->orWhere('last_online_at', '<', now()->subDays(30))))
            ->orderByDesc('last_online_at');
    }

    /**
     * Bulk-assign the selected devices to a user, device group, or strategy (or clear it).
     */
    public function bulkUpdate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['array', 'max:1000'],
            'ids.*' => ['integer'],
            // When true, apply to every device matching the current filter, not just `ids`.
            'all' => ['nullable', 'boolean'],
            // The toolbar's filters, carried over so "all matching" means the same set the
            // operator was looking at. Each is whitelisted again by filters().
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:16'],
            'owner' => ['nullable', 'string', 'max:20'],
            'group' => ['nullable', 'string', 'max:20'],
            'os' => ['nullable', 'string', 'max:60'],
            'version' => ['nullable', 'string', 'max:60'],
            'seen' => ['nullable', 'string', 'max:16'],
            'field' => ['required', Rule::in(['user_id', 'device_group_id', 'strategy_id'])],
            'value' => ['nullable', 'integer'],
        ]);

        $value = $data['value'] ?? null;
        $actor = $request->user();

        if ($data['field'] === 'user_id' && $value === null) {
            $this->scope->authorizeUnrestricted($actor, 'devices.edit');
        }

        // A non-null value must reference an existing target for the chosen field.
        if ($value !== null) {
            if ($data['field'] === 'user_id') {
                $target = User::find($value);
                if ($target === null) {
                    return back()->withErrors(['value' => 'The selected target no longer exists.']);
                }
                $this->scope->authorizeUser($actor, $target, 'devices.edit');
            } elseif ($data['field'] === 'device_group_id') {
                if (! DeviceGroup::whereKey($value)->exists()) {
                    return back()->withErrors(['value' => 'The selected target no longer exists.']);
                }
                $this->scope->authorizeDeviceGroup($actor, (int) $value, 'devices.edit');
            } else {
                if (! Strategy::whereKey($value)->exists()) {
                    return back()->withErrors(['value' => 'The selected target no longer exists.']);
                }
                $this->scope->authorizeStrategy($actor, (int) $value, 'devices.edit');
            }
        }

        if ($request->boolean('all')) {
            // Whole filtered set (every page), not just the checked rows. The filters arrive
            // in the same shape as the list's URL, so the toolbar and "all matching" cannot
            // disagree about which devices "matching" means.
            $filters = $this->whitelistValues(
                $this->filters($request),
                $this->distinctValues($actor, 'os'),
                $this->distinctValues($actor, 'version'),
            );
            $query = $this->devicesQuery($actor, 'devices.edit', $filters);
        } else {
            if (empty($data['ids'])) {
                return back()->withErrors(['ids' => 'Select at least one device.']);
            }
            $ids = array_values(array_map('intval', $data['ids']));
            $this->scope->authorizeDeviceIds($actor, $ids, 'devices.edit');
            $query = Device::whereIn('id', $ids);
        }

        $count = $query->update([$data['field'] => $value]);

        $labels = ['user_id' => 'owner', 'device_group_id' => 'device group', 'strategy_id' => 'strategy'];

        return back()->with('status', "Updated the {$labels[$data['field']]} on {$count} device(s).");
    }

    /**
     * GET /admin/devices/search?q= — live picker results (id + label), capped, for the
     * searchable combobox so device lists with thousands of rows stay usable.
     */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $devices = $this->scope->scopeDevices(Device::query(), $request->user(), 'devices.view')
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('rustdesk_id', 'like', "%{$q}%")
                ->orWhere('hostname', 'like', "%{$q}%")
                ->orWhere('alias', 'like', "%{$q}%")))
            ->orderBy('rustdesk_id')
            ->limit(20)
            ->get(['id', 'rustdesk_id', 'hostname', 'alias']);

        return response()->json($devices->map(fn (Device $d) => [
            'id' => $d->id,
            'text' => ($d->hostname ?: $d->alias ?: $d->rustdesk_id).' ('.$d->rustdesk_id.')',
        ])->all());
    }

    public function edit(Request $request, Device $device): View
    {
        $actor = $request->user();
        $this->scope->authorizeDevice($actor, $device, 'devices.view');

        // Owner is chosen via a searchable combobox, so only the current owner is loaded here.
        $device->load('user:id,username');
        $scopePermission = $actor->hasPermission('devices.edit') ? 'devices.edit' : 'devices.view';
        $deviceGroups = $this->scope->scopeDeviceGroups(DeviceGroup::query(), $actor, $scopePermission)
            ->orderBy('name')->get(['id', 'name']);
        $strategies = $this->scope->scopeStrategies(Strategy::query(), $actor, $scopePermission)
            ->orderBy('name')->get(['id', 'name']);

        return view('admin.devices.edit', compact('device', 'deviceGroups', 'strategies'));
    }

    public function update(Request $request, Device $device): JsonResponse
    {
        $actor = $request->user();
        $this->scope->authorizeDevice($actor, $device, 'devices.edit');

        $data = $request->validate([
            'alias' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:255'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'device_group_id' => ['nullable', 'integer', 'exists:device_groups,id'],
            'strategy_id' => ['nullable', 'integer', 'exists:strategies,id'],
            'approved' => ['nullable', 'boolean'],
        ]);

        $ownerId = array_key_exists('user_id', $data) ? $data['user_id'] : $device->user_id;
        if ($ownerId === null && $device->user_id !== null) {
            $this->scope->authorizeUnrestricted($actor, 'devices.edit');
        } elseif ($ownerId !== null) {
            $this->scope->authorizeUser($actor, User::findOrFail($ownerId), 'devices.edit');
        }
        if (($data['device_group_id'] ?? null) !== null) {
            $this->scope->authorizeDeviceGroup($actor, (int) $data['device_group_id'], 'devices.edit');
        }
        if (($data['strategy_id'] ?? null) !== null) {
            $this->scope->authorizeStrategy($actor, (int) $data['strategy_id'], 'devices.edit');
        }

        $updates = [];
        foreach (['alias', 'note', 'user_id', 'device_group_id', 'strategy_id', 'approved'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $field === 'approved' ? (bool) $data[$field] : $data[$field];
            }
        }
        $device->fill($updates)->save();

        return response()->json([]);
    }

    public function destroy(Request $request, Device $device): RedirectResponse
    {
        $this->scope->authorizeDevice($request->user(), $device, 'devices.edit');

        DB::transaction(function () use ($device): void {
            // The assignment tables have no foreign key to devices, so a deleted device would
            // otherwise leave an assignment selecting nothing. Its audit history keys on the
            // peer id and stays.
            StrategyAssignment::query()
                ->where('target_type', StrategyAssignment::TARGET_DEVICE)
                ->where('target_id', $device->id)
                ->delete();
            $device->delete();
        });

        return redirect()
            ->route('admin.devices.index')
            ->with('status', 'Device deleted.');
    }
}
