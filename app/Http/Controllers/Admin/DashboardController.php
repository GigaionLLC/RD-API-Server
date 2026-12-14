<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditConn;
use App\Models\Device;
use App\Models\User;
use App\Services\AdminScopeService;
use App\Services\DeviceOnlineStatus;
use App\Services\ServerHealth;
use App\Services\SetupGuide;
use App\Support\DashboardAnnouncement;
use App\Support\SignInFailures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Overview dashboard: device/user counts, failed sign-ins, recent activity, a 14-day
 * connections sparkline, server health and the operator's announcement.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly AdminScopeService $scope,
        private readonly SetupGuide $setup,
        private readonly ServerHealth $health,
        private readonly SignInFailures $signInFailures,
        private readonly DashboardAnnouncement $announcement,
    ) {}

    public function index(Request $request): View
    {
        DeviceOnlineStatus::sweep();

        $actor = $request->user();

        $stats = $this->tiles($actor, withTrend: true);

        $recentDevices = $this->scope->scopeDevices(Device::query(), $actor, 'dashboard.view')
            ->orderByDesc('last_online_at')
            ->limit(8)
            ->get()
            ->map(fn (Device $d) => [
                'id' => $d->rustdesk_id,
                'hostname' => $d->hostname ?: $d->alias ?: $d->rustdesk_id,
                'os' => $d->os,
                'online' => (bool) $d->is_online,
                'last_seen' => $d->last_online_at?->diffForHumans(),
            ])
            ->all();

        // Connections per day for the last 14 days (action = new).
        $days = 14;
        $start = Carbon::today()->subDays($days - 1);

        $counts = $this->scope->scopePeerRecords(AuditConn::query(), $actor, 'dashboard.view')
            ->where('action', AuditConn::ACTION_NEW)
            ->where('created_at', '>=', $start)
            ->select(DB::raw('DATE(created_at) as d'), DB::raw('COUNT(*) as c'))
            ->groupBy('d')
            ->pluck('c', 'd')
            ->all();

        // New devices per day over the same window (by first-seen / created_at).
        $deviceCounts = $this->scope->scopeDevices(Device::query(), $actor, 'dashboard.view')
            ->where('created_at', '>=', $start)
            ->select(DB::raw('DATE(created_at) as d'), DB::raw('COUNT(*) as c'))
            ->groupBy('d')
            ->pluck('c', 'd')
            ->all();

        $chartSeries = [];
        $deviceSeries = [];
        $chartCategories = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i);
            $key = $day->toDateString();
            $chartSeries[] = (int) ($counts[$key] ?? 0);
            $deviceSeries[] = (int) ($deviceCounts[$key] ?? 0);
            $chartCategories[] = $day->format('M j');
        }

        // Required setup steps only — three cheap queries — so the card costs nothing extra
        // once a deployment is fully configured, and little while it is not.
        $setup = $this->setup->summary($actor);

        // Server health (one cheap query per row at worst) and the operator's announcement.
        $health = $this->health->checks();
        $healthStatus = $this->health->overallStatus();
        $announcement = $this->announcement->current();

        return view('admin.dashboard', compact(
            'stats',
            'recentDevices',
            'chartSeries',
            'deviceSeries',
            'chartCategories',
            'setup',
            'health',
            'healthStatus',
            'announcement'
        ));
    }

    /**
     * The stat cards, in one place.
     *
     * The page and the live refresh both render these, so a card cannot mean one thing on load
     * and another fifteen seconds later. `$withTrend` skips the 24-48 h comparison query: a
     * period-over-period percentage does not change while someone watches the page, so the
     * polled endpoint does not pay for it.
     *
     * @return list<array{key: string, label: string, value: string, icon: string, tone: string, trend: array{dir: string, pct: int}|null}>
     */
    private function tiles(User $actor, bool $withTrend): array
    {
        $deviceCount = $this->scope->scopeDevices(Device::query(), $actor, 'dashboard.view')->count();
        $onlineCount = $this->scope->scopeDevices(Device::query(), $actor, 'dashboard.view')
            ->where('is_online', true)->count();
        $userCount = $this->scope->scopeUsers(User::query(), $actor, 'dashboard.view')->count();

        $since = Carbon::now()->subHours(24);
        $sessions24h = $this->scope->scopePeerRecords(AuditConn::query(), $actor, 'dashboard.view')
            ->where('action', AuditConn::ACTION_NEW)
            ->where('created_at', '>=', $since)
            ->count();

        $sessionsTrend = null;
        if ($withTrend) {
            // Prior 24h (24–48h ago) for a trend delta on the Sessions card.
            $sessionsPrev24h = $this->scope->scopePeerRecords(AuditConn::query(), $actor, 'dashboard.view')
                ->where('action', AuditConn::ACTION_NEW)
                ->whereBetween('created_at', [Carbon::now()->subHours(48), $since])
                ->count();
            $sessionsTrend = $this->trend($sessions24h, $sessionsPrev24h);
        }

        return [
            ['key' => 'devices', 'label' => 'Total Devices', 'value' => number_format($deviceCount), 'icon' => 'ri-computer-line', 'tone' => 'primary', 'trend' => null],
            ['key' => 'online', 'label' => 'Online Now', 'value' => number_format($onlineCount), 'icon' => 'ri-base-station-line', 'tone' => 'success', 'trend' => null],
            ['key' => 'users', 'label' => 'Users', 'value' => number_format($userCount), 'icon' => 'ri-user-line', 'tone' => 'warning', 'trend' => null],
            ['key' => 'sessions', 'label' => 'Sessions (24h)', 'value' => number_format($sessions24h), 'icon' => 'ri-exchange-line', 'tone' => 'danger', 'trend' => $sessionsTrend],
            // Every console and client sign-in attempt is recorded (App\Services\LoginAttemptRecorder),
            // so this is the number of rejected attempts in the window, not an estimate.
            ['key' => 'signins', 'label' => 'Failed sign-ins (24h)', 'value' => number_format($this->signInFailures->countSince($since)), 'icon' => 'ri-shield-keyhole-line', 'tone' => 'info', 'trend' => null],
        ];
    }

    /**
     * GET /admin/dashboard/live — the stat cards as JSON, for the console's polling refresh.
     *
     * The cards, no chart data, no recent-device list: this is called every fifteen seconds
     * per open dashboard, and the point is to keep the numbers honest without the page reload.
     */
    public function live(Request $request): JsonResponse
    {
        DeviceOnlineStatus::sweep();

        $tiles = $this->tiles($request->user(), withTrend: false);

        return response()
            ->json([
                'tiles' => array_map(
                    static fn (array $tile): array => ['key' => $tile['key'], 'value' => $tile['value']],
                    $tiles,
                ),
                'generated_at' => now()->toIso8601String(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * A simple period-over-period trend descriptor for a stat card, or null when there's no
     * prior baseline to compare against.
     *
     * @return array{dir: string, pct: int}|null
     */
    private function trend(int $current, int $previous): ?array
    {
        if ($previous <= 0) {
            return null;
        }

        $pct = (int) round((($current - $previous) / $previous) * 100);

        return ['dir' => $pct < 0 ? 'down' : 'up', 'pct' => abs($pct)];
    }
}
