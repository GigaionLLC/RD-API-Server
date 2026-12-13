@extends('layouts.admin')
@section('title', 'User groups')

@php
    $typeLabels = [
        \App\Models\Group::TYPE_DEFAULT => 'Default',
        \App\Models\Group::TYPE_SHARED => 'Shared',
    ];
    $canEdit = auth()->user()->hasPermission('groups.edit');
    $canViewDeviceGroups = auth()->user()->hasPermission('device_groups.view');
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.groups.index'])
            <p class="rd-page-header__eyebrow">People</p>
            <h1 class="rd-page-header__title">User groups</h1>
            <p class="rd-page-header__description">Groups of people. A user group decides which devices its members may reach, and which administrators only see that group's people.</p>
        </div>
        <div class="rd-page-header__actions rd-actions--wrap">
            @if ($canViewDeviceGroups)
            <a href="{{ route('admin.device-groups.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-device-line" aria-hidden="true"></i> Device Groups</a>
            @endif
            @if ($canEdit)
            <a href="{{ route('admin.groups.create') }}" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> New group</a>
            @endif
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="User groups" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Members</th>
                        <th>Note</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($groups as $group)
                    <tr>
                        <td><span class="rd-table__primary">{{ $group->name }}</span></td>
                        <td><span class="rd-badge rd-badge--muted">{{ $typeLabels[$group->type] ?? 'Unknown' }}</span></td>
                        <td class="rd-muted">{{ $memberCounts[$group->id] ?? 0 }}</td>
                        <td class="rd-muted">{{ $group->note ?: '—' }}</td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <a href="{{ route('admin.groups.edit', $group) }}" class="rd-btn rd-btn--ghost"><i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}</a>
                                @if ($canEdit)
                                <form method="POST" action="{{ route('admin.groups.destroy', $group) }}" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            aria-label="Delete the {{ $group->name }} user group"
                                            title="Delete group"
                                            data-confirm="Delete the “{{ $group->name }}” user group?"
                                            data-confirm-title="Delete user group"
                                            data-confirm-action="Delete group"
                                            @if (($memberCounts[$group->id] ?? 0) > 0) data-confirm-require="{{ $group->name }}" @endif
                                            data-confirm-effects="{{ json_encode(array_values(array_filter([
                                                ($memberCounts[$group->id] ?? 0) === 1
                                                    ? '1 user becomes ungrouped. Their account, devices and sign-in stay as they are.'
                                                    : ((($memberCounts[$group->id] ?? 0) > 1)
                                                        ? $memberCounts[$group->id].' users become ungrouped. Their accounts, devices and sign-ins stay as they are.'
                                                        : null),
                                                'Access rules that named this group — to your devices or to another group\'s devices — are removed.',
                                            ]))) }}"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5"><div class="rd-empty"><i class="rd-empty__icon ri-group-line" aria-hidden="true"></i><p class="rd-empty__title">No user groups yet</p><p class="rd-empty__body">A user group is how a set of people shares access: members can be allowed to reach another group's devices, and a delegated administrator can be limited to one group.</p>@if ($canEdit)<div class="rd-empty__actions"><a class="rd-btn rd-btn--primary" href="{{ route('admin.groups.create') }}">Create the first user group</a></div>@endif</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $groups])
    </div>
@endsection
