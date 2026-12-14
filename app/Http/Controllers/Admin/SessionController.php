<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditConn;
use App\Models\Device;
use App\Models\User;
use App\Services\AdminScopeService;
use App\Services\ForceDisconnect;
use App\Support\DeviceFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Live sessions = currently-open connections, derived from the audit stream (a "new" event
 * with no later matching "close"). Admins can force-disconnect a session, a device, or a whole
 * selection: the connection ids are queued in the cache and delivered to the controlled device on
 * its next heartbeat (SystemController returns `disconnect: [...]`, which the RustDesk client
 * honors). See App\Services\ForceDisconnect.
 */
class SessionController extends Controller
{
    public function __construct(
        private readonly AdminScopeService $scope,
        private readonly ForceDisconnect $disconnects,
    ) {}

    public function index(Request $request): View
    {
        $sessions = $this->activeSessionsQuery($request->user(), 'sessions.view')
            ->with('webClientSession.user:id,username')
            ->orderByDesc('id')
            ->paginate(20);

        // Map peer ids to device hostnames for display.
        $hostnames = Device::whereIn('rustdesk_id', $sessions->pluck('peer_id')->unique())
            ->pluck('hostname', 'rustdesk_id');

        return view('admin.sessions.index', compact('sessions', 'hostnames'));
    }

    /**
     * GET /admin/sessions/live — the open connections as JSON, for the polling refresh.
     *
     * Same query as the page (same scope, same "no close event yet" definition), so a session
     * appears and disappears here exactly when it does in the audit stream. Unlike the device
     * list, rows are meant to be rebuilt: a session that ended has to leave the table, and the
     * only row state is the disconnect button.
     */
    public function live(Request $request): JsonResponse
    {
        $actor = $request->user();

        $sessions = $this->activeSessionsQuery($actor, 'sessions.view')
            ->orderByDesc('id')
            ->paginate(20);

        $hostnames = Device::whereIn('rustdesk_id', $sessions->pluck('peer_id')->unique())
            ->pluck('hostname', 'rustdesk_id');

        return response()
            ->json([
                'total' => $sessions->total(),
                'can_disconnect' => $actor->hasPermission('sessions.edit'),
                'rows' => $sessions->getCollection()->map(static fn (AuditConn $session): array => [
                    'peer_id' => $session->peer_id,
                    'conn_id' => (int) $session->conn_id,
                    'host' => $hostnames[$session->peer_id] ?? $session->peer_id,
                    'from' => $session->from_name ?: ($session->from_peer ?: '—'),
                    'ip' => $session->ip ?: '—',
                    'type' => AuditConn::CONNECTION_TYPES[$session->type] ?? ('Type '.$session->type),
                    'started' => $session->created_at?->diffForHumans() ?? '—',
                ])->values()->all(),
                'generated_at' => now()->toIso8601String(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'peer_id' => ['required', 'string'],
            'conn_id' => ['required', 'integer'],
        ]);

        abort_unless($this->activeSessionsQuery($request->user(), 'sessions.edit')
            ->where('peer_id', $data['peer_id'])
            ->where('conn_id', $data['conn_id'])
            ->exists(), 403, 'This session is outside your administrative scope or is no longer active.');

        $this->disconnects->queue((string) $data['peer_id'], [(int) $data['conn_id']]);

        return back()->with('status', 'Disconnect requested — it will apply on the device\'s next heartbeat.');
    }

    /**
     * POST /admin/devices/{device}/disconnect — every connection this device has open.
     *
     * The device list is where an operator notices a session that should not be running, so the
     * action lives there. It is still a session control: it needs `sessions.edit`, and the device
     * has to be inside that permission's scope.
     */
    public function disconnectDevice(Request $request, Device $device): RedirectResponse
    {
        $this->scope->authorizeDevice($request->user(), $device, 'sessions.edit');

        $queued = $this->disconnects->disconnectDevice($device);

        return back()->with('status', $queued === 0
            ? 'No open connection is on record for '.$device->rustdesk_id.'.'
            : 'Disconnect requested for '.$queued.' '.Str::plural('connection', $queued)
                .' on '.$device->rustdesk_id.'. It applies on the device\'s next heartbeat.');
    }

    /**
     * POST /admin/devices/disconnect — the bulk half of the same action.
     *
     * `ids` are device primary keys; `all` with the current filter selects every device the operator
     * can see under `sessions.edit`, matching the bulk-assign bar on the same page.
     */
    public function disconnectMany(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['array'],
            'ids.*' => ['integer'],
            'all' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'owner' => ['nullable', 'string', 'max:20'],
            'group' => ['nullable', 'string', 'max:20'],
            'os' => ['nullable', 'string', 'max:60'],
            'version' => ['nullable', 'string', 'max:60'],
            'seen' => ['nullable', 'string', 'max:16'],
        ]);

        $actor = $request->user();

        if ($request->boolean('all')) {
            // Same toolbar filters as the list the operator selected from, so "all matching this
            // filter" never reaches a device that was not on screen.
            $devices = DeviceFilter::apply(
                $this->scope->scopeDevices(Device::query(), $actor, 'sessions.edit'),
                DeviceFilter::fromRequest($request),
            )->get();
        } else {
            $ids = array_values(array_map('intval', $data['ids'] ?? []));
            if ($ids === []) {
                return back()->withErrors(['ids' => 'Select at least one device.']);
            }

            $this->scope->authorizeDeviceIds($actor, $ids, 'sessions.edit');
            $devices = Device::query()->whereIn('id', $ids)->get();
        }

        $connections = 0;
        foreach ($devices as $device) {
            $connections += $this->disconnects->disconnectDevice($device);
        }

        return back()->with('status', $connections === 0
            ? 'No open connection is on record for the selected '.Str::plural('device', $devices->count()).'.'
            : 'Disconnect requested for '.$connections.' '.Str::plural('connection', $connections)
                .' across '.$devices->count().' '.Str::plural('device', $devices->count())
                .'. It applies on each device\'s next heartbeat.');
    }

    /** @return Builder<AuditConn> */
    private function activeSessionsQuery(User $actor, string $permission): Builder
    {
        return $this->scope->scopePeerRecords(AuditConn::query(), $actor, $permission)
            ->where('action', AuditConn::ACTION_NEW)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('audit_conns as c2')
                    ->whereColumn('c2.peer_id', 'audit_conns.peer_id')
                    ->whereColumn('c2.conn_id', 'audit_conns.conn_id')
                    ->where('c2.action', AuditConn::ACTION_CLOSE)
                    ->whereColumn('c2.id', '>', 'audit_conns.id');
            });
    }
}
