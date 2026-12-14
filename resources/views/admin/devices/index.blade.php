@extends('layouts.admin')
@section('title', 'All devices')

@php
    $pageOnline = $devices->getCollection()->where('is_online', true)->count();
    $canEdit = auth()->user()->hasPermission('devices.edit');
    $canFilterByOwner = auth()->user()->hasPermission('users.view');
    $canOpenSetupGuide = auth()->user()->hasPermission('dashboard.view');
    $activeFilterCount = count(array_filter([
        $filters['q'],
        $filters['status'],
        $filters['owner'],
        $filters['group'],
        $filters['os'],
        $filters['version'],
        $filters['seen'],
    ], fn ($value) => $value !== null && $value !== ''));
@endphp

@section('content')
    @include('admin.partials.flash')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.devices.index'])
                <p class="rd-page-header__eyebrow">Device inventory</p>
                <h1 class="rd-page-header__title">All devices</h1>
                <p class="rd-page-header__description">Every RustDesk client that has reported to this server, with its owner, policy and when it was last seen.</p>
            </div>
            <div class="rd-page-header__actions">
                <a class="rd-btn rd-btn--ghost" href="{{ route('admin.devices.export', request()->query()) }}">
                    <i class="ri-download-2-line" aria-hidden="true"></i> Export CSV
                </a>
            </div>
        </header>

        <section class="rd-summary" aria-label="Device results summary">
            <div class="rd-summary__item rd-summary__item--primary">
                <span class="rd-summary__icon" aria-hidden="true"><i class="ri-computer-line"></i></span>
                <div><p class="rd-summary__value">{{ number_format($devices->total()) }}</p><p class="rd-summary__label">Matching devices</p></div>
            </div>
            <div class="rd-summary__item rd-summary__item--info">
                <span class="rd-summary__icon" aria-hidden="true"><i class="ri-pages-line"></i></span>
                <div><p class="rd-summary__value">{{ number_format($devices->count()) }}</p><p class="rd-summary__label">Shown on this page</p></div>
            </div>
            <div class="rd-summary__item rd-summary__item--success">
                <span class="rd-summary__icon" aria-hidden="true"><i class="ri-base-station-line"></i></span>
                <div><p class="rd-summary__value">{{ number_format($pageOnline) }}</p><p class="rd-summary__label">Online on this page</p></div>
            </div>
            <div class="rd-summary__item rd-summary__item--warning">
                <span class="rd-summary__icon" aria-hidden="true"><i class="ri-filter-3-line"></i></span>
                <div>
                    <p class="rd-summary__value">{{ $activeFilterCount === 0 ? 'None' : $activeFilterCount }}</p>
                    <p class="rd-summary__label">{{ $activeFilterCount === 1 ? 'Filter applied' : 'Filters applied' }}</p>
                </div>
            </div>
        </section>

        <section class="rd-card rd-card--flush" aria-labelledby="device-results-title">
            <h2 class="visually-hidden" id="device-results-title">Device results</h2>
            <form method="GET" action="{{ route('admin.devices.index') }}" class="rd-toolbar rd-toolbar--stack">
                <div class="rd-toolbar__group rd-grow">
                    <label class="visually-hidden" for="deviceSearch">Search devices</label>
                    <input class="rd-input rd-toolbar__search" id="deviceSearch" type="search" name="q"
                           value="{{ $filters['q'] }}" placeholder="Search ID, hostname, or alias"
                           data-rd-quick-search autocomplete="off"
                           aria-describedby="deviceSearchHelp">
                    <button class="rd-btn rd-btn--primary" type="submit"><i class="ri-search-line" aria-hidden="true"></i> Search</button>
                    <span class="rd-help rd-nowrap" id="deviceSearchHelp">Press <kbd class="rd-kbd">/</kbd> to jump here.</span>
                    @if ($filtered)
                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.devices.index') }}">Reset filters</a>
                    @endif
                </div>
                <div class="rd-toolbar__group rd-toolbar__group--wrap">
                    <div class="rd-field rd-field--inline">
                        <label class="rd-label rd-label--inline" for="deviceStatus">Status</label>
                        <select class="rd-select rd-toolbar__control" id="deviceStatus" name="status" onchange="this.form.submit()">
                            <option value="">Any</option>
                            <option value="online" @selected($filters['status'] === 'online')>Online</option>
                            <option value="offline" @selected($filters['status'] === 'offline')>Offline</option>
                        </select>
                    </div>
                    <div class="rd-field rd-field--inline">
                        <label class="rd-label rd-label--inline" for="deviceSeen">Last seen</label>
                        <select class="rd-select rd-toolbar__control" id="deviceSeen" name="seen" onchange="this.form.submit()">
                            <option value="">Any time</option>
                            @foreach ($seenOptions as $value => $label)
                                <option value="{{ $value }}" @selected($filters['seen'] === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($canFilterByOwner)
                        <div class="rd-field rd-field--inline">
                            <label class="rd-label rd-label--inline" for="deviceOwnerSearch">Owner</label>
                            {{-- A fleet has thousands of users: searched, not listed. --}}
                            <div class="rd-combo rd-toolbar__control rd-max-w-sm" id="deviceOwnerCombo"
                                 data-url="{{ route('admin.users.search') }}"
                                 data-value="{{ $filters['owner'] }}"
                                 data-text="{{ $ownerName }}">
                                <input type="hidden" name="owner" value="{{ $filters['owner'] }}">
                                <input type="text" class="rd-input rd-combo__input" id="deviceOwnerSearch"
                                       value="{{ $ownerName }}" placeholder="Any owner…" autocomplete="off">
                                <div class="rd-combo__menu"></div>
                            </div>
                        </div>
                    @endif
                    <div class="rd-field rd-field--inline">
                        <label class="rd-label rd-label--inline" for="deviceGroup">Device group</label>
                        <select class="rd-select rd-toolbar__control" id="deviceGroup" name="group" onchange="this.form.submit()">
                            <option value="">Any group</option>
                            @foreach ($deviceGroups as $groupOption)
                                <option value="{{ $groupOption->id }}" @selected($filters['group'] === (int) $groupOption->id)>{{ $groupOption->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($osOptions !== [])
                        <div class="rd-field rd-field--inline">
                            <label class="rd-label rd-label--inline" for="deviceOs">OS</label>
                            <select class="rd-select rd-toolbar__control" id="deviceOs" name="os" onchange="this.form.submit()">
                                <option value="">Any OS</option>
                                @foreach ($osOptions as $osOption)
                                    <option value="{{ $osOption }}" @selected($filters['os'] === $osOption)>{{ $osOption }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @if ($versionOptions !== [])
                        <div class="rd-field rd-field--inline">
                            <label class="rd-label rd-label--inline" for="deviceVersion">Client version</label>
                            <select class="rd-select rd-toolbar__control" id="deviceVersion" name="version" onchange="this.form.submit()">
                                <option value="">Any version</option>
                                @foreach ($versionOptions as $versionOption)
                                    <option value="{{ $versionOption }}" @selected($filters['version'] === $versionOption)>{{ $versionOption }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>
                <p class="rd-muted rd-nowrap">{{ number_format($devices->total()) }} {{ Str::plural('result', $devices->total()) }}</p>
            </form>

            {{-- Bulk-assign bar (shown when at least one device is selected). --}}
            @if ($canEdit)
            <form method="POST" id="bulkForm" action="{{ route('admin.devices.bulk') }}" class="rd-bulkbar rd-actions--wrap" hidden>
                @csrf
                <div class="rd-bulkbar__count" aria-live="polite">
                    <strong id="bulkCount"></strong>
                    <span id="bulkAllWrap" class="rd-muted" hidden>
                        <span aria-hidden="true">·</span>
                        <a href="#" id="bulkSelectAll">Select all {{ $devices->total() }} matching this filter</a>
                        <span id="bulkAllOn" hidden>All {{ $devices->total() }} matching devices selected · <a href="#" id="bulkSelectAllClear">Clear</a></span>
                    </span>
                </div>
                <div class="rd-bulkbar__actions rd-actions--wrap">
                    <label class="visually-hidden" for="bulkField">Field to update</label>
                    <select class="rd-select rd-max-w-sm" id="bulkField" name="field">
                        <option value="user_id">Set owner</option>
                        <option value="device_group_id">Set device group</option>
                        <option value="strategy_id">Set strategy</option>
                    </select>
                    {{-- User: searchable combobox; group/strategy: plain selects. Blank clears the value. --}}
                    <div class="rd-combo rd-max-w-md" data-field="user_id" data-url="{{ route('admin.users.search') }}">
                        <input type="hidden" name="value">
                        <input type="text" class="rd-input rd-combo__input" aria-label="Owner" placeholder="Search user… (blank = none)" autocomplete="off">
                        <div class="rd-combo__menu"></div>
                    </div>
                    <select class="rd-select rd-max-w-md" name="value" data-field="device_group_id" aria-label="Device group" hidden disabled>
                        <option value="">— None —</option>
                        @foreach ($deviceGroups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach
                    </select>
                    <select class="rd-select rd-max-w-md" name="value" data-field="strategy_id" aria-label="Strategy" hidden disabled>
                        <option value="">— None —</option>
                        @foreach ($strategies as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
                    </select>
                    <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-check-line" aria-hidden="true"></i> Apply</button>
                    <button type="button" class="rd-btn rd-btn--ghost" id="bulkClear">Clear selection</button>
                    <span id="bulkIds"></span>
                </div>
            </form>
            @endif

            <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Devices table">
                <table class="rd-table">
                    <thead>
                        <tr>
                            @if ($canEdit)
                                <th><label class="rd-check"><input type="checkbox" id="checkAll"><span class="visually-hidden">Select all devices on this page</span></label></th>
                            @endif
                            <th>Device</th>
                            <th>OS</th>
                            <th>Owner</th>
                            <th>Policy</th>
                            <th>Status</th>
                            <th>Last seen</th>
                            <th><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse ($devices as $device)
                        <tr>
                            @if ($canEdit)
                                <td><label class="rd-check"><input class="dev-check" type="checkbox" value="{{ $device->id }}"><span class="visually-hidden">Select {{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}</span></label></td>
                            @endif
                            <td>
                                <span class="rd-table__primary">{{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}</span>
                                <span class="rd-table__meta">@include('admin.partials.peer-id', ['peerId' => $device->rustdesk_id, 'label' => 'RustDesk ID of '.($device->hostname ?: $device->alias ?: $device->rustdesk_id)])</span>
                            </td>
                            <td class="rd-muted">{{ $device->os ?: '—' }}</td>
                            <td class="rd-muted">{{ $device->user->username ?? '—' }}</td>
                            <td>
                                @php
                                    $origin = $policyOrigin->for($device);
                                    $policyLabel = $policyOrigin->label($device);
                                @endphp
                                @if ($origin['strategy_id'] === null && $origin['name'] !== '')
                                    {{-- No assignment of its own: say so, and say which policy does apply. --}}
                                    <span class="rd-badge rd-badge--muted" title="No device, owner or device-group assignment applies, so the default policy ({{ $origin['name'] }}) is pushed.">Inherited (default)</span>
                                    <span class="rd-table__meta">{{ $origin['name'] }}</span>
                                @elseif ($origin['strategy_id'] === null)
                                    <span class="rd-badge rd-badge--warning">No policy</span>
                                    <span class="rd-table__meta">No default policy is set</span>
                                @else
                                    <span class="rd-table__meta">{{ $policyLabel }}</span>
                                @endif
                            </td>
                            <td>
                                @php
                                    // One entry per device on the page, from the heartbeat plus the
                                    // optional rendezvous presence query. The fallback only matters if
                                    // the controller ever renders a device it did not pass here.
                                    $status = $onlineStatus[$device->rustdesk_id] ?? [
                                        'online' => (bool) $device->is_online,
                                        'label' => $device->is_online ? 'heartbeat' : '',
                                        'help' => '',
                                    ];
                                @endphp
                                <span class="rd-badge rd-badge--{{ $status['online'] ? 'online' : 'offline' }}">
                                    <span class="dot" aria-hidden="true"></span>{{ $status['online'] ? 'Online' : 'Offline' }}
                                </span>
                                @if ($status['label'] !== '')
                                    {{-- Which source says so. Silent when presence is off, which is
                                         the default and the only state most deployments are in. --}}
                                    <span class="rd-table__meta" title="{{ $status['help'] }}">{{ $status['label'] }}</span>
                                @endif
                            </td>
                            <td class="rd-muted">{{ $device->last_online_at?->diffForHumans() ?? '—' }}</td>
                            <td>
                                <div class="rd-table__actions">
                                    <a href="{{ route('admin.remote', ['peer' => $device->rustdesk_id]) }}" class="rd-btn rd-btn--ghost" title="Open the remote control screen with this ID filled in. Nothing connects until you press Connect there."><i class="ri-remote-control-line" aria-hidden="true"></i> Connect</a>
                                    <a href="{{ route('admin.devices.edit', $device) }}" class="rd-btn rd-btn--ghost"><i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}</a>
                                    @if ($canEdit)
                                    <form method="POST" action="{{ route('admin.devices.destroy', $device) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-icon-btn rd-icon-btn--danger"
                                                aria-label="Delete {{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}"
                                                title="Delete device"
                                                data-confirm="Delete “{{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}”? Its history and policy assignment go with it."
                                                data-confirm-title="Delete device"
                                                data-confirm-action="Delete device"
                                                data-confirm-effects="{{ json_encode([
                                                    'The device disappears from the inventory; it registers again only if a client with this ID reports in.',
                                                    'Its connection, file-transfer and sign-in history stays in the audit log.',
                                                    'Any policy assigned to it alone is removed with it.',
                                                ]) }}"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                    </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canEdit ? 8 : 7 }}">
                                <div class="rd-empty">
                                    <i class="ri-computer-line rd-empty__icon" aria-hidden="true"></i>
                                    @if ($filtered)
                                        <p class="rd-empty__title">No devices match these filters</p>
                                        <p class="rd-empty__body">The fleet has devices; none of them match every filter you set. Try one at a time, or reset the filters to see everything you may view.</p>
                                        <div class="rd-empty__actions">
                                            <a class="rd-btn rd-btn--ghost" href="{{ route('admin.devices.index') }}">Reset filters</a>
                                        </div>
                                    @else
                                        <p class="rd-empty__title">No devices yet</p>
                                        <p class="rd-empty__body">Devices appear here after a RustDesk client configured with this server's ID server and API address logs in or sends its first heartbeat.</p>
                                        <div class="rd-empty__actions">
                                            <a class="rd-btn rd-btn--primary" href="{{ route('admin.client-config.index') }}">Install &amp; connect</a>
                                            @if ($canOpenSetupGuide)
                                                <a class="rd-btn rd-btn--ghost" href="{{ route('admin.setup') }}">Open the setup guide</a>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @include('admin.partials.pagination', ['paginator' => $devices])
        </section>
    </div>
@endsection

@if ($canEdit)
@push('scripts')
<script>
    $(function () {
        function selectedIds() {
            return $('.dev-check:checked').map(function () { return this.value; }).get();
        }

        var applyAll = false;
        var pageCount = {{ $devices->count() }};
        var total = {{ $devices->total() }};

        function resetApplyAll() {
            applyAll = false;
            $('#bulkAllOn').prop('hidden', true);
            $('#bulkSelectAll').prop('hidden', false);
        }

        function refreshBulk() {
            var n = selectedIds().length;
            var visible = n > 0;
            $('#bulkCount').text(applyAll ? '' : (n + (n === 1 ? ' device selected' : ' devices selected')));
            $('#bulkForm').prop('hidden', !visible).toggleClass('is-visible', visible);
            $('#bulkAllWrap').prop('hidden', !(visible && n === pageCount && total > pageCount));
            if (!visible) { resetApplyAll(); }
        }

        $('#checkAll').on('change', function () {
            $('.dev-check').prop('checked', this.checked);
            $(this).prop('indeterminate', false);
            resetApplyAll();
            refreshBulk();
        });

        $(document).on('change', '.dev-check', function () {
            var all = $('.dev-check'), checked = $('.dev-check:checked');
            $('#checkAll')
                .prop('checked', all.length > 0 && checked.length === all.length)
                .prop('indeterminate', checked.length > 0 && checked.length < all.length);
            resetApplyAll();
            refreshBulk();
        });

        $('#bulkClear').on('click', function () {
            $('.dev-check, #checkAll').prop('checked', false);
            $('#checkAll').prop('indeterminate', false);
            resetApplyAll();
            refreshBulk();
        });

        $('#bulkSelectAll').on('click', function (e) {
            e.preventDefault();
            applyAll = true;
            $(this).prop('hidden', true);
            $('#bulkAllOn').prop('hidden', false);
            $('#bulkCount').text('');
        });

        $('#bulkSelectAllClear').on('click', function (e) {
            e.preventDefault();
            resetApplyAll();
            refreshBulk();
        });

        // Swap the value control to match the chosen field (combo for user, select otherwise).
        function syncBulkField() {
            var field = $('#bulkField').val();
            $('#bulkForm [data-field]').each(function () {
                var $el = $(this), match = $el.data('field') === field;
                $el.prop('hidden', !match);
                if ($el.is('select')) {
                    $el.prop('disabled', !match);
                } else {
                    var $hidden = $el.find('input[type="hidden"]');
                    $hidden.prop('disabled', !match);
                    if (!match) { $hidden.val(''); $el.find('.rd-combo__input').val(''); }
                }
            });
        }

        $('#bulkField').on('change', syncBulkField);
        syncBulkField();

        // Submit the checked IDs, or the all-matching flag and current filter.
        $('#bulkForm').on('submit', function (e) {
            e.preventDefault();
            var form = this;
            var ids = selectedIds();
            if (!applyAll && !ids.length) {
                return;
            }
            var message = applyAll
                ? 'Apply this change to all ' + total + ' devices matching the current filter?'
                : 'Apply this change to ' + ids.length + ' selected device(s)?';

            RD.confirm(message, {
                title: 'Apply bulk device change',
                action: 'Apply change',
                danger: false
            }).done(function (confirmed) {
                if (!confirmed) { return; }
                var $box = $('#bulkIds').empty();
                if (applyAll) {
                    $('<input type="hidden" name="all" value="1">').appendTo($box);
                    // The same filters the list was built with, so "all matching" is the set
                    // the operator is looking at and not the whole fleet.
                    $.each(@json($filters), function (name, value) {
                        if (value !== null && value !== '') {
                            $('<input type="hidden">').attr('name', name).val(value).appendTo($box);
                        }
                    });
                } else {
                    ids.forEach(function (id) {
                        $('<input type="hidden" name="ids[]">').val(id).appendTo($box);
                    });
                }
                window.HTMLFormElement.prototype.submit.call(form);
            });
        });
    });
</script>
@endpush
@endif
