@extends('layouts.admin')
@section('title', 'Available client options')

@section('content')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                <div class="rd-breadcrumb" aria-label="Breadcrumb">Policies &amp; Rollout / Client Config / Available options</div>
                <p class="rd-page-header__eyebrow">Reference</p>
                <h1 class="rd-page-header__title">Available options</h1>
                <p class="rd-page-header__description">Every option the RustDesk client defines and the route that actually applies it. Read-only: nothing here changes a strategy or a device.</p>
            </div>
        </header>

        @include('admin.client_config.subnav', ['clientConfigPage' => 'options'])

        <section class="rd-card" aria-labelledby="option-legend-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Legend</p>
                    <h2 class="rd-card__title" id="option-legend-title">What each apply route means</h2>
                </div>
            </div>
            <div class="rd-card__body">
                <dl class="rd-legend">
                    <div class="rd-legend__item">
                        <dt>Strategy</dt>
                        <dd>Pushed to devices by a strategy.</dd>
                    </div>
                    <div class="rd-legend__item">
                        <dt><code class="rd-code">--option</code></dt>
                        <dd>Run on an installed client as administrator or root.</dd>
                    </div>
                    <div class="rd-legend__item">
                        <dt>Local / default TOML</dt>
                        <dd>Per-user file on the viewing computer.</dd>
                    </div>
                    <div class="rd-legend__item">
                        <dt>Custom-built client only</dt>
                        <dd>Needs a signed custom client; this server cannot change it.</dd>
                    </div>
                </dl>
            </div>
        </section>

        <section class="rd-card rd-card--quiet" aria-labelledby="option-filters-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Filters</p>
                    <h2 class="rd-card__title" id="option-filters-title">Narrow the list</h2>
                </div>
                <p class="rd-muted rd-nowrap" id="optionCount" aria-live="polite">{{ count($rows) }} of {{ count($rows) }} options</p>
            </div>
            <div class="rd-card__body rd-stack rd-stack--sm">
                <div class="rd-toolbar" role="search" aria-label="Filter client options">
                    <div class="rd-toolbar__group rd-grow">
                        <label class="visually-hidden" for="optionSearch">Search by label or key</label>
                        <input class="rd-input rd-toolbar__search" id="optionSearch" type="search" value="{{ $filters['q'] }}" placeholder="Search label or key" autocomplete="off">
                        <label class="visually-hidden" for="optionTier">Filter by tier</label>
                        <select class="rd-select rd-toolbar__control" id="optionTier">
                            <option value="">All tiers</option>
                            @foreach ($tierLabels as $tierValue => $tierLabel)
                                <option value="{{ $tierValue }}" @selected($filters['tier'] === $tierValue)>{{ $tierLabel }}</option>
                            @endforeach
                        </select>
                        <label class="visually-hidden" for="optionRoute">Filter by apply route</label>
                        <select class="rd-select rd-toolbar__control" id="optionRoute">
                            <option value="">All apply routes</option>
                            @foreach ($routeLabels as $routeValue => $routeLabel)
                                <option value="{{ $routeValue }}" @selected($filters['route'] === $routeValue)>{{ $routeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rd-toolbar__group">
                        <label class="rd-check"><input type="checkbox" id="optionDeny" @checked($filters['deny'])><span>Deny-listed only</span></label>
                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.client-config.options') }}">Reset filters</a>
                    </div>
                </div>
                <p class="rd-help">Filters run in this page. Without JavaScript the table below still lists every option.</p>
            </div>
        </section>

        <section class="rd-card rd-card--flush" aria-labelledby="option-table-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Catalog</p>
                    <h2 class="rd-card__title" id="option-table-title">Client options</h2>
                </div>
                <p class="rd-muted rd-nowrap">{{ count($rows) }} keys</p>
            </div>
            <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Client option catalog">
                <table class="rd-table rd-table--compact">
                    <caption class="visually-hidden">Every RustDesk client option, sorted by tier then key</caption>
                    <thead>
                        <tr>
                            <th scope="col">Option</th>
                            <th scope="col">Key</th>
                            <th scope="col">Tier</th>
                            <th scope="col">Apply routes</th>
                            <th scope="col">Notices</th>
                            <th scope="col">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr data-option-row
                                data-key="{{ $row['key'] }}"
                                data-label="{{ $row['label'] }}"
                                data-tier="{{ $row['tier'] }}"
                                data-routes="{{ implode(' ', $row['routes']) }}"
                                data-deny="{{ $row['deny_listed_since'] ? '1' : '0' }}">
                                <td class="rd-table__primary">{{ $row['label'] }}</td>
                                <td><code class="rd-code">{{ $row['key'] }}</code></td>
                                <td>{{ $tierLabels[$row['tier']] ?? $row['tier'] }}</td>
                                <td>
                                    @forelse ($row['routes'] as $route)
                                        @if (! $loop->first)<span class="rd-muted" aria-hidden="true"> · </span>@endif
                                        @if ($route === \App\Support\ClientOptionCatalog::ROUTE_OPTION_CLI)
                                            <code class="rd-code">{{ $routeLabels[$route] }}</code>
                                        @else
                                            {{ $routeLabels[$route] ?? $route }}
                                        @endif
                                    @empty
                                        <span class="rd-muted">No route</span>
                                    @endforelse
                                </td>
                                <td>
                                    <div class="rd-option-flags">
                                        @if ($row['deny_listed_since'])
                                            <span class="rd-badge rd-badge--warning">Ignored in server pushes since {{ $row['deny_listed_since'] }}</span>
                                        @endif
                                        @if ($row['sensitive'])
                                            <span class="rd-badge rd-badge--danger">Secret value</span>
                                        @endif
                                        @if ($row['min_client'])
                                            <span class="rd-badge rd-badge--info">RustDesk {{ $row['min_client'] }} or newer</span>
                                        @endif
                                    </div>
                                    @unless ($row['deny_listed_since'] || $row['sensitive'] || $row['min_client'])
                                        <span class="rd-muted">—</span>
                                    @endunless
                                </td>
                                <td class="rd-help">{{ $row['note'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                        <tr data-option-empty hidden>
                            <td colspan="6">
                                <div class="rd-empty">
                                    <i class="ri-filter-off-line rd-empty__icon" aria-hidden="true"></i>
                                    <p class="rd-empty__title">No option matches these filters</p>
                                    <p class="rd-empty__body">Clear the search, or pick a wider tier or apply route.</p>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        var $rows = $('[data-option-row]');
        var $count = $('#optionCount');
        var $empty = $('[data-option-empty]');
        var total = $rows.length;

        // Read every filter from its control and every row value from its own data attribute:
        // no catalog or request value is ever serialised into this script.
        function applyFilters() {
            var query = String($('#optionSearch').val() || '').trim().toLowerCase();
            var tier = String($('#optionTier').val() || '');
            var route = String($('#optionRoute').val() || '');
            var denyOnly = $('#optionDeny').is(':checked');
            var shown = 0;

            $rows.each(function () {
                var $row = $(this);
                var label = String($row.attr('data-label') || '').toLowerCase();
                var key = String($row.attr('data-key') || '').toLowerCase();
                var matches = (query === '' || label.indexOf(query) !== -1 || key.indexOf(query) !== -1)
                    && (tier === '' || String($row.attr('data-tier') || '') === tier)
                    && (route === '' || String($row.attr('data-routes') || '').split(' ').indexOf(route) !== -1)
                    && (!denyOnly || String($row.attr('data-deny') || '0') === '1');

                $row.prop('hidden', !matches);
                if (matches) { shown += 1; }
            });

            $empty.prop('hidden', shown !== 0);
            $count.text(shown + ' of ' + total + ' options');
        }

        $('#optionSearch').on('input', applyFilters);
        $('#optionTier, #optionRoute, #optionDeny').on('change', applyFilters);

        applyFilters();
    });
</script>
@endpush
