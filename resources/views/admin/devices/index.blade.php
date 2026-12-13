@extends('layouts.admin')
@section('title', 'All devices')

@php
    $statusFilter = in_array($status, ['online', 'offline', 'client_old'], true) ? $status : '';
    $filtersActive = $q !== '' || $statusFilter !== '';
    $pageOnline = $devices->getCollection()->where('is_online', true)->count();
    $canEdit = auth()->user()->hasPermission('devices.edit');
    $floor = $minClientVersion ?? \App\Support\ClientVersion::floor();
@endphp

@section('content')
    @include('admin.partials.flash')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.devices.index'])
                <p class="rd-page-header__eyebrow">Device inventory</p>
                <h1 class="rd-page-header__title">All devices</h1>
                <p class="rd-page-header__description">Find endpoints, assess their current state, and update ownership or rollout policy in bulk.</p>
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
            <div class="rd-summary__item rd-summary__item--{{ ($outdatedCount ?? 0) > 0 ? 'danger' : 'success' }}">
                <span class="rd-summary__icon" aria-hidden="true"><i class="ri-{{ ($outdatedCount ?? 0) > 0 ? 'error-warning' : 'shield-check' }}-line"></i></span>
                <div>
                    <p class="rd-summary__value">
                        <a href="{{ route('admin.devices.index', array_merge(request()->except('page'), ['status' => 'client_old'])) }}">{{ number_format($outdatedCount ?? 0) }}</a>
                    </p>
                    <p class="rd-summary__label">Client older than {{ e($floor) }}</p>
                </div>
            </div>
        </section>

        <section class="rd-card rd-card--flush" aria-labelledby="device-results-title">
            <h2 class="visually-hidden" id="device-results-title">Device results</h2>
            <form method="GET" action="{{ route('admin.devices.index') }}" class="rd-toolbar">
                <div class="rd-toolbar__group rd-grow">
                    <label class="visually-hidden" for="deviceSearch">Search devices</label>
                    <input class="rd-input rd-toolbar__search" id="deviceSearch" type="search" name="q" value="{{ $q }}" placeholder="Search ID, hostname, or alias">
                    <label class="visually-hidden" for="deviceStatus">Filter by status</label>
                    <select class="rd-select rd-toolbar__control" id="deviceStatus" name="status" onchange="this.form.submit()">
                        <option value="">All statuses</option>
                        <option value="online" @selected($statusFilter === 'online')>Online</option>
                        <option value="offline" @selected($statusFilter === 'offline')>Offline</option>
                        <option value="client_old" @selected($statusFilter === 'client_old')>Client older than {{ e($floor) }}</option>
                    </select>
                    <button class="rd-btn rd-btn--primary" type="submit"><i class="ri-search-line" aria-hidden="true"></i> Search</button>
                    @if ($filtersActive)
                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.devices.index') }}">Reset filters</a>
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
                    <button type="submit" class="rd-btn rd-btn--primary" id="bulkApply"><i class="ri-check-line" aria-hidden="true"></i> Apply</button>
                    @if (auth()->user()->hasPermission('sessions.edit'))
                        <button type="button" class="rd-btn rd-btn--ghost" id="bulkDisconnect"><i class="ri-link-unlink" aria-hidden="true"></i> Disconnect</button>
                    @endif
                    <button type="button" class="rd-btn rd-btn--danger" id="bulkDelete"><i class="ri-delete-bin-line" aria-hidden="true"></i> Delete</button>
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
                                <span class="rd-table__meta rd-mono">{{ $device->rustdesk_id }}</span>
                                @if ($device->clientVersionBelowFloor())
                                    {{-- Advisory only: the device keeps working. See ClientVersion. --}}
                                    <span class="rd-badge rd-badge--warning" title="This device reports RustDesk {{ $device->version }}. Version {{ $floor }} or newer is supported; upgrade it when convenient.">
                                        <i class="ri-error-warning-line" aria-hidden="true"></i> Client too old · {{ $device->version }}
                                    </span>
                                @endif
                            </td>
                            <td class="rd-muted">{{ $device->os ?: '—' }}</td>
                            <td class="rd-muted">{{ $device->user->username ?? '—' }}</td>
                            <td>
                                <span class="rd-badge rd-badge--{{ $device->is_online ? 'online' : 'offline' }}">
                                    <span class="dot" aria-hidden="true"></span>{{ $device->is_online ? 'Online' : 'Offline' }}
                                </span>
                            </td>
                            <td class="rd-muted">{{ $device->last_online_at?->diffForHumans() ?? '—' }}</td>
                            <td>
                                <div class="rd-table__actions">
                                    <a href="{{ route('admin.remote', ['peer' => $device->rustdesk_id]) }}" class="rd-btn rd-btn--ghost" title="Open the remote control screen with this ID filled in. Nothing connects until you press Connect there."><i class="ri-remote-control-line" aria-hidden="true"></i> Connect</a>
                                    <a href="{{ route('admin.devices.edit', $device) }}" class="rd-btn rd-btn--ghost"><i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}</a>
                                    @if (auth()->user()->hasPermission('sessions.edit'))
                                    <form method="POST" action="{{ route('admin.devices.disconnect', $device) }}" class="m-0">
                                        @csrf
                                        <button type="submit" class="rd-icon-btn" aria-label="Disconnect open sessions on {{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}" title="Disconnect every open session on this device" data-confirm="Disconnect every open session on this device? The device closes them on its next heartbeat (within a few seconds)." data-confirm-title="Disconnect sessions" data-confirm-action="Disconnect" data-confirm-tone="primary"><i class="ri-link-unlink" aria-hidden="true"></i></button>
                                    </form>
                                    @endif
                                    @if ($canEdit)
                                    <form method="POST" action="{{ route('admin.devices.destroy', $device) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-icon-btn rd-icon-btn--danger" aria-label="Delete {{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}" title="Delete device" data-confirm="Delete this device? This cannot be undone."><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                    </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canEdit ? 7 : 6 }}">
                                <div class="rd-empty">
                                    <i class="ri-computer-line rd-empty__icon" aria-hidden="true"></i>
                                    <p class="rd-empty__title">{{ $filtersActive ? 'No devices match these filters' : 'No devices have checked in yet' }}</p>
                                    <p class="rd-empty__body">{{ $filtersActive ? 'Try a broader search or reset the current filters.' : 'Devices appear here after their first heartbeat.' }}</p>
                                    @if ($filtersActive)
                                        <div class="rd-empty__actions"><a class="rd-btn rd-btn--ghost" href="{{ route('admin.devices.index') }}">Reset filters</a></div>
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

    @if ($canEdit)
    {{-- Type-to-confirm for the one bulk action that cannot be undone from the console. --}}
    <div class="modal fade" id="bulkDeleteDialog" tabindex="-1" aria-labelledby="bulkDeleteTitle" aria-describedby="bulkDeleteHelp" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title fs-6" id="bulkDeleteTitle">Delete devices</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="rd-muted" id="bulkDeleteSummary"></p>
                    <label class="rd-label" for="bulkDeleteConfirm">Type <span class="rd-mono">DELETE</span> to confirm</label>
                    <input class="rd-input rd-input--mono" id="bulkDeleteConfirm" autocomplete="off" spellcheck="false" aria-describedby="bulkDeleteHelp">
                    <span class="rd-help" id="bulkDeleteHelp">
                        The device records are removed and those clients are refused until they re-enroll.
                        Their audit history stays.
                    </span>
                </div>
                <div class="modal-footer">
                    <button type="button" class="rd-btn rd-btn--ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="rd-btn rd-btn--danger" id="bulkDeleteRun" disabled>Delete devices</button>
                </div>
            </div>
        </div>
    </div>
    @endif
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

        // One form, three destinations: assign (the default), disconnect, delete. The clicked
        // control picks the target; the submit handler fills the selection and, unless the action
        // already asked for confirmation (the type-to-confirm dialog), asks once via RD.confirm.
        var pending = null;

        function fillSelection() {
            var $box = $('#bulkIds').empty();
            var ids = selectedIds();
            if (applyAll) {
                $('<input type="hidden" name="all" value="1">').appendTo($box);
                $('<input type="hidden" name="q">').val(@json($q)).appendTo($box);
                $('<input type="hidden" name="status">').val(@json($statusFilter)).appendTo($box);
            } else {
                ids.forEach(function (id) {
                    $('<input type="hidden" name="ids[]">').val(id).appendTo($box);
                });
            }
            return ids;
        }

        function countLabel(n) {
            return applyAll ? 'all ' + total + ' devices matching the current filter'
                : n + ' selected device(s)';
        }

        function submitBulk(target) {
            pending = target;
            $('#bulkForm').trigger('submit');
        }

        $('#bulkApply').on('click', function () {
            pending = null;
        });

        $('#bulkForm').on('submit', function (e) {
            e.preventDefault();
            var form = this;
            var target = pending || {
                url: form.action,
                method: 'POST',
                message: 'Apply this change to ' + (applyAll ? 'all ' + total + ' devices matching the current filter?' : selectedIds().length + ' selected device(s)?'),
                title: 'Apply bulk device change',
                action: 'Apply change',
                danger: false
            };
            var ids = fillSelection();
            if (!applyAll && !ids.length) {
                return;
            }

            // The spoofed method and the typed confirmation belong to this submission only, so a
            // later assign or disconnect from the same form cannot inherit either of them.
            $('#bulkForm input[name="confirm"]').remove();
            if (target.confirm) {
                $('<input type="hidden" name="confirm">').val(target.confirm).appendTo(form);
            }

            var $method = $('#bulkMethod');
            if (!$method.length) {
                $method = $('<input type="hidden" name="_method" id="bulkMethod">').appendTo(form);
            }
            $method.val(target.method);
            form.action = target.url;

            function go() {
                window.HTMLFormElement.prototype.submit.call(form);
            }

            if (target.skipConfirm) {
                go();
                return;
            }

            RD.confirm(target.message, {
                title: target.title,
                action: target.action,
                danger: target.danger !== false
            }).done(function (confirmed) {
                if (confirmed) { go(); }
            });
        });

        var $disconnectButton = $('#bulkDisconnect');
        if ($disconnectButton.length) {
            $disconnectButton.on('click', function () {
                var ids = selectedIds();
                if (!applyAll && !ids.length) { return; }
                submitBulk({
                    url: @json(route('admin.devices.disconnect-many')),
                    method: 'POST',
                    message: 'Disconnect every open session on ' + countLabel(applyAll ? total : ids.length)
                        + '? Each device closes them on its next heartbeat.',
                    title: 'Disconnect sessions',
                    action: 'Disconnect',
                    danger: false
                });
            });
        }

        var $deleteButton = $('#bulkDelete');
        if ($deleteButton.length) {
            var deleteDialog = document.getElementById('bulkDeleteDialog');
            var deleteModal = new bootstrap.Modal(deleteDialog);
            var $confirmInput = $('#bulkDeleteConfirm');
            var $run = $('#bulkDeleteRun');

            $deleteButton.on('click', function () {
                var ids = selectedIds();
                if (!applyAll && !ids.length) { return; }
                $('#bulkDeleteSummary').text('This deletes ' + countLabel(applyAll ? total : ids.length) + '.');
                $confirmInput.val('');
                $run.prop('disabled', true);
                deleteModal.show();
            });

            $confirmInput.on('input', function () {
                $run.prop('disabled', this.value !== 'DELETE');
            });

            $run.on('click', function () {
                if ($confirmInput.val() !== 'DELETE') { return; }
                deleteModal.hide();
                submitBulk({
                    url: @json(route('admin.devices.bulk-delete')),
                    method: 'DELETE',
                    confirm: 'DELETE',
                    skipConfirm: true
                });
            });
        }
    });
</script>
@endpush
@endif
