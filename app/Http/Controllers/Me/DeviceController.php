<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\DeviceOnlineStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only inventory of the devices this account owns, plus the one field it may change: the
 * alias. Ownership is enforced by scoping every query to `user_id`, so another account's device
 * id is simply not found.
 */
class DeviceController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        // The dashboard sweep keeps "online" truthful without a scheduler in the runtime image.
        DeviceOnlineStatus::sweep();

        $q = trim((string) $request->query('q', ''));

        $devices = Device::query()
            ->where('user_id', $user->id)
            ->when($q !== '', fn ($query) => $query->where(function ($nested) use ($q): void {
                $nested->where('rustdesk_id', 'like', "%{$q}%")
                    ->orWhere('hostname', 'like', "%{$q}%")
                    ->orWhere('alias', 'like', "%{$q}%");
            }))
            ->orderByDesc('last_online_at')
            ->orderBy('rustdesk_id')
            ->paginate(20)
            ->appends($request->query());

        return view('me.devices.index', [
            'devices' => $devices,
            'q' => $q,
        ]);
    }

    /**
     * Rename this device's alias. Nothing else about the device is editable from here: owner,
     * group, strategy and approval stay console concerns.
     */
    public function update(Request $request, string $device): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = Device::query()
            ->where('user_id', $user->id)
            ->whereKey(ctype_digit($device) ? (int) $device : 0)
            ->first();

        if ($record === null) {
            return redirect()->route('me.devices.index')->with('warning', 'That device is not on your account.');
        }

        $data = $request->validate([
            'alias' => ['nullable', 'string', 'max:255'],
        ]);

        $alias = trim((string) ($data['alias'] ?? ''));

        $record->forceFill(['alias' => $alias === '' ? null : $alias])->save();

        return redirect()
            ->route('me.devices.index')
            ->with('status', $alias === ''
                ? "Cleared the alias on {$record->rustdesk_id}."
                : "Renamed {$record->rustdesk_id} to {$alias}.");
    }
}
