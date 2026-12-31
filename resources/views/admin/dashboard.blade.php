@extends('layouts.admin')
@section('title', 'Dashboard')

@php
    // Placeholder values until the dashboard controller/service is wired.
    $stats = $stats ?? [
        ['label' => 'Total Devices',   'value' => '—', 'icon' => 'ri-computer-line',     'tone' => 'primary', 'trend' => null],
        ['label' => 'Online Now',      'value' => '—', 'icon' => 'ri-base-station-line',  'tone' => 'success', 'trend' => null],
        ['label' => 'Users',           'value' => '—', 'icon' => 'ri-user-line',          'tone' => 'warning', 'trend' => null],
        ['label' => 'Sessions (24h)',  'value' => '—', 'icon' => 'ri-exchange-line',      'tone' => 'danger',  'trend' => null],
    ];
    $recentDevices = $recentDevices ?? [];
    // Inline array literals can't go directly inside @json(); compute defaults here.
    $chartSeries = $chartSeries ?? [3, 5, 4, 7, 6, 9, 8, 11, 7, 10, 12, 9, 13, 11];
    $deviceSeries = $deviceSeries ?? [];
    $chartCategories = $chartCategories ?? [];
    // Required setup steps still to do; the card disappears once none are left.
    $setup = $setup ?? ['done' => 0, 'total' => 0, 'remaining' => 0];
    // Server health rows (App\Services\ServerHealth) and the operator's announcement.
    $health = $health ?? [];
    $healthStatus = $healthStatus ?? 'unknown';
    $announcement = $announcement ?? ['html' => null, 'level' => 'info', 'updated_at' => null, 'text' => ''];
@endphp

@section('content')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.dashboard'])
                <p class="rd-page-header__eyebrow">Remote operations</p>
                <h1 class="rd-page-header__title">Dashboard</h1>
                <p class="rd-page-header__description">
                    How many devices this server knows, how many are online now, and what connected recently.
                </p>
                <p class="rd-live" id="dashboardLive" data-live-state="live" role="status" aria-live="off">
                    <span class="rd-live__dot" aria-hidden="true"></span>
                    <span class="rd-live__text">Live</span>
                </p>
            </div>
            @if (auth()->user()?->hasPermission('devices.view'))
                <div class="rd-page-header__actions">
                    <a href="{{ route('admin.devices.index') }}" class="rd-btn rd-btn--primary">
                        <i class="ri-computer-line" aria-hidden="true"></i> Manage devices
                    </a>
                </div>
            @endif
        </header>

        @if (! empty($announcement['html']))
            @php
                // Levels map onto the callout tones the design system already defines.
                $announcementTone = match ($announcement['level'] ?? 'info') {
                    'critical' => 'danger',
                    'warning' => 'warning',
                    default => 'info',
                };
                $announcementIcon = match ($announcementTone) {
                    'danger' => 'ri-error-warning-line',
                    'warning' => 'ri-alert-line',
                    default => 'ri-megaphone-line',
                };
            @endphp
            <section class="rd-announcement" aria-labelledby="announcement-title">
                <div class="rd-callout rd-callout--{{ $announcementTone }}">
                    <i class="{{ $announcementIcon }}" aria-hidden="true"></i>
                    <div>
                        <p class="rd-card__eyebrow" id="announcement-title">
                            Announcement
                            @if ($announcement['updated_at'])
                                <span class="rd-muted">· posted {{ $announcement['updated_at']->diffForHumans() }}</span>
                            @endif
                        </p>
                        <div class="rd-announcement__body">{!! $announcement['html'] !!}</div>
                    </div>
                </div>
            </section>
        @endif

        @if ($setup['remaining'] > 0)
            <section class="rd-card rd-card--quiet" aria-labelledby="setup-progress-title">
                <div class="rd-card__body">
                    <div class="rd-row rd-justify-between rd-actions--wrap">
                        <div class="rd-stack rd-stack--sm">
                            <p class="rd-card__eyebrow">Guided setup</p>
                            <h2 class="rd-card__title" id="setup-progress-title">
                                Finish setting up: {{ $setup['done'] }} of {{ $setup['total'] }} required steps done
                            </h2>
                            <p class="rd-help">
                                The setup guide walks through the connection details, device groups
                                and strategies in the order a new server needs them.
                            </p>
                        </div>
                        <a href="{{ route('admin.setup') }}" class="rd-btn rd-btn--primary">
                            <i class="ri-route-line" aria-hidden="true"></i> Open setup guide
                        </a>
                    </div>
                </div>
            </section>
        @endif

        <section aria-labelledby="fleet-summary-title">
            <h2 class="visually-hidden" id="fleet-summary-title">Fleet summary</h2>
            <div class="rd-summary rd-summary--five">
                @foreach ($stats as $s)
                    <article class="rd-summary__item rd-summary__item--{{ $s['tone'] }}" data-live-tile="{{ $s['key'] ?? '' }}">
                        <span class="rd-summary__icon" aria-hidden="true"><i class="{{ $s['icon'] }}"></i></span>
                        <div>
                            <p class="rd-summary__label">{{ $s['label'] }}</p>
                            <div class="rd-summary__value-row">
                                <p class="rd-summary__value">{{ $s['value'] }}</p>
                                @if (!empty($s['trend']))
                                    @php
                                        $t = $s['trend'];
                                    @endphp
                                    <span class="rd-summary__trend rd-summary__trend--{{ $t['dir'] }}" title="Compared with the previous 24 hours">
                                        <i class="{{ $t['dir'] === 'down' ? 'ri-arrow-down-line' : 'ri-arrow-up-line' }}" aria-hidden="true"></i>
                                        {{ $t['pct'] }}%
                                        <span class="visually-hidden">{{ $t['dir'] === 'down' ? 'decrease' : 'increase' }}</span>
                                    </span>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        <div class="rd-dashboard-grid">
            <section class="rd-card rd-dashboard-grid__activity" aria-labelledby="activity-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Telemetry</p>
                        <h2 class="rd-card__title" id="activity-title">Activity over 14 days</h2>
                    </div>
                    @if (auth()->user()?->hasPermission('audit.view'))
                        <a href="{{ route('admin.audit.connections') }}" class="rd-btn rd-btn--ghost">Review logs</a>
                    @endif
                </div>
                <div class="rd-card__body">
                    <div id="connChart" class="rd-chart" role="img" aria-label="Connections and new devices over the last 14 days"></div>
                </div>
            </section>

            <section class="rd-card rd-card--flush" aria-labelledby="recent-devices-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Latest heartbeat</p>
                        <h2 class="rd-card__title" id="recent-devices-title">Recent devices</h2>
                    </div>
                    @if (auth()->user()?->hasPermission('devices.view'))
                        <a href="{{ route('admin.devices.index') }}" class="rd-btn rd-btn--ghost">View all</a>
                    @endif
                </div>
                <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Recent devices table">
                    <table class="rd-table rd-table--compact">
                        <thead><tr><th>Device</th><th>OS</th><th>Status</th><th>Last seen</th></tr></thead>
                        <tbody>
                        @forelse ($recentDevices as $d)
                            <tr>
                                <td>
                                    <span class="rd-table__primary">{{ $d['hostname'] ?? $d['id'] }}</span>
                                    <span class="rd-table__meta rd-mono">{{ $d['id'] }}</span>
                                </td>
                                <td class="rd-muted">{{ $d['os'] ?? '—' }}</td>
                                <td>
                                    <span class="rd-badge rd-badge--{{ ($d['online'] ?? false) ? 'online' : 'offline' }}">
                                        <span class="dot" aria-hidden="true"></span>{{ ($d['online'] ?? false) ? 'Online' : 'Offline' }}
                                    </span>
                                </td>
                                <td class="rd-muted">{{ $d['last_seen'] ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4">
                                    <div class="rd-empty">
                                        <i class="ri-radar-line rd-empty__icon" aria-hidden="true"></i>
                                        <p class="rd-empty__title">Waiting for the first heartbeat</p>
                                        <p class="rd-empty__body">Devices will appear here after they contact the API server.</p>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <section class="rd-card rd-card--flush" aria-labelledby="server-health-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Operability</p>
                    <h2 class="rd-card__title" id="server-health-title">Server health</h2>
                    <p class="rd-help">Checked on this page load. No credentials are shown here — only whether a value is set.</p>
                </div>
                <span class="rd-badge rd-badge--{{ $healthStatus === 'ok' ? 'online' : ($healthStatus === 'fail' ? 'offline' : 'warning') }}">
                    <span class="dot" aria-hidden="true"></span>{{ ucfirst($healthStatus) }}
                </span>
            </div>
            <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Server health checks">
                <table class="rd-table rd-table--compact">
                    <thead>
                        <tr>
                            <th>Component</th>
                            <th>Status</th>
                            <th>Detail</th>
                            <th>Next step</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse ($health as $check)
                        @php
                            $checkBadge = match ($check['status']) {
                                'ok' => 'online',
                                'warn' => 'warning',
                                'fail' => 'offline',
                                default => 'muted',
                            };
                            $checkLabel = match ($check['status']) {
                                'ok' => 'OK',
                                'warn' => 'Attention',
                                'fail' => 'Failing',
                                default => 'Unknown',
                            };
                        @endphp
                        <tr>
                            <td class="rd-table__primary">{{ $check['label'] }}</td>
                            <td>
                                <span class="rd-badge rd-badge--{{ $checkBadge }}">
                                    <span class="dot" aria-hidden="true"></span>{{ $checkLabel }}
                                </span>
                            </td>
                            <td class="rd-muted rd-break">{{ $check['detail'] }}</td>
                            <td class="rd-muted rd-break">{{ $check['hint'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4">
                                <div class="rd-empty">
                                    <i class="ri-heart-pulse-line rd-empty__icon" aria-hidden="true"></i>
                                    <p class="rd-empty__title">No health checks available</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
<script src="{{ asset('assets/vendor/apexcharts/apexcharts.min.js') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/apexcharts/apexcharts.min.js')), 0, 12) }}"></script>
<script>
    $(function () {
        var series = @json($chartSeries);
        var devices = @json($deviceSeries);
        var cats   = @json($chartCategories);
        RD.areaChart('#connChart', [
            { name: 'Connections', data: series },
            { name: 'New devices', data: devices }
        ], cats, ['primary', 'info']);

        // Keep the four cards honest without reloading the page. The chart, the setup card and
        // the recent-device table are not polled: they describe history, not current state.
        RD.livePoll({
            url: @json(route('admin.dashboard.live')),
            status: '#dashboardLive',
            onData: function (data) {
                $.each(data.tiles || [], function (_, tile) {
                    $('[data-live-tile="' + tile.key + '"]').find('.rd-summary__value').text(tile.value);
                });
            }
        });
    });
</script>
@endpush
