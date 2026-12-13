@extends('layouts.admin')
@section('title', 'Device policies')
@php($canEdit = auth()->user()->hasPermission('strategies.edit'))

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.strategies.index'])
            <p class="rd-page-header__eyebrow">Client policy</p>
            <h1 class="rd-page-header__title">Device policies</h1>
            <p class="rd-page-header__description">The client settings this server pushes to RustDesk clients — one policy is a strategy, in RustDesk's own vocabulary — and which devices, owners or groups receive each one.</p>
        </div>
        @if ($canEdit)
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.strategies.create') }}" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> New device policy</a>
        </div>
        @endif
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Device policies" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Status</th>
                        <th>Options</th>
                        <th>Assigned to</th>
                        <th>Devices</th>
                        <th>Note</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($strategies as $strategy)
                    @php($pinned = (int) ($deviceCounts[$strategy->id] ?? 0))
                    @php($inUse = $pinned > 0 || $strategy->assignments_count > 0 || $strategy->is_default)
                    <tr>
                        <td>
                            <div class="rd-actions rd-actions--wrap">
                                <span class="rd-table__primary">{{ $strategy->name }}</span>
                                @if ($strategy->is_default)<span class="rd-badge rd-badge--online"><i class="ri-star-fill" aria-hidden="true"></i> Default</span>@endif
                            </div>
                        </td>
                        <td>
                            <span class="rd-badge rd-badge--{{ $strategy->enabled ? 'online' : 'offline' }}">
                                <span class="dot"></span>{{ $strategy->enabled ? 'Enabled' : 'Disabled' }}
                            </span>
                        </td>
                        <td class="rd-muted">{{ count($strategy->options ?? []) }}</td>
                        <td class="rd-muted">{{ $strategy->assignments_count }}</td>
                        <td class="rd-muted">{{ $pinned }}</td>
                        <td class="rd-muted">{{ $strategy->note ?: '—' }}</td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                @if ($canEdit)
                                <form method="POST" action="{{ route('admin.strategies.default', $strategy) }}" class="m-0">
                                    @csrf
                                    <button type="submit" class="rd-icon-btn" title="{{ $strategy->is_default ? 'Unset as default' : 'Set as default (fallback for unassigned devices)' }}" aria-label="{{ $strategy->is_default ? 'Unset '.$strategy->name.' as default' : 'Set '.$strategy->name.' as default' }}">
                                        <i class="{{ $strategy->is_default ? 'ri-star-fill' : 'ri-star-line' }}" aria-hidden="true"></i>
                                    </button>
                                </form>
                                @endif
                                <a href="{{ route('admin.strategies.edit', $strategy) }}" class="rd-btn rd-btn--ghost"><i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}</a>
                                @if ($canEdit)
                                <form method="POST" action="{{ route('admin.strategies.destroy', $strategy) }}" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            aria-label="Delete the {{ $strategy->name }} device policy"
                                            title="Delete device policy"
                                            data-confirm="Delete the “{{ $strategy->name }}” device policy?"
                                            data-confirm-title="Delete device policy"
                                            data-confirm-action="Delete policy"
                                            @if ($inUse) data-confirm-require="{{ $strategy->name }}" @endif
                                            data-confirm-effects="{{ json_encode(array_values(array_filter([
                                                $pinned === 1
                                                    ? '1 device pinned to it goes back to the policy it inherits (the default one, unless its owner or group has a policy).'
                                                    : ($pinned > 1
                                                        ? $pinned.' devices pinned to it go back to the policy they inherit (the default one, unless their owner or group has a policy).'
                                                        : null),
                                                $strategy->assignments_count === 1
                                                    ? 'Its 1 device, owner or group assignment is removed.'
                                                    : ($strategy->assignments_count > 1
                                                        ? 'Its '.$strategy->assignments_count.' device, owner or group assignments are removed.'
                                                        : null),
                                                $strategy->is_default
                                                    ? 'It is the default policy, so devices with no assignment of their own stop receiving one until another default is set.'
                                                    : null,
                                            ]))) }}"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-list-settings-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No device policies yet</p>
                                <p class="rd-empty__body">A device policy sets the RustDesk client options this server enforces — security settings, network relays, quality limits — and is pushed over heartbeat to the devices, owners or groups you assign it to.</p>
                                @if ($canEdit)
                                    <div class="rd-empty__actions">
                                        <a class="rd-btn rd-btn--primary" href="{{ route('admin.strategies.create') }}">Create the first device policy</a>
                                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.client-config.options') }}">See what each option does</a>
                                    </div>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $strategies])
    </div>
@endsection
