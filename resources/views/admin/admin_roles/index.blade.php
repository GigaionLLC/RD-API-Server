@extends('layouts.admin')
@section('title', 'Admin roles')

@php
    $typeLabels = [
        \App\Models\AdminRole::TYPE_GLOBAL => 'Global',
        \App\Models\AdminRole::TYPE_INDIVIDUAL => 'Individual',
        \App\Models\AdminRole::TYPE_GROUP => 'Group-scoped',
    ];
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.roles.index'])
            <p class="rd-page-header__eyebrow">People</p>
            <h1 class="rd-page-header__title">Admin roles</h1>
            <p class="rd-page-header__description">What a delegated administrator may do. A role holds permissions and, optionally, the user groups it is limited to; a full administrator passes every check.</p>
        </div>
        @if ($canEdit)
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.roles.create') }}" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> New role</a>
        </div>
        @endif
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Admin roles" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Permissions</th>
                        <th>Members</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($roles as $role)
                    <tr>
                        <td><span class="rd-table__primary">{{ $role->name }}</span></td>
                        <td><span class="rd-badge rd-badge--muted">{{ $typeLabels[$role->type] ?? 'Unknown' }}</span></td>
                        <td class="rd-muted">
                            @if ($role->type === \App\Models\AdminRole::TYPE_GLOBAL)
                                Full access
                            @else
                                {{ count((array) $role->perms) }} granted
                            @endif
                        </td>
                        <td class="rd-muted">{{ $role->users_count }}</td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <a href="{{ route('admin.roles.edit', $role) }}" class="rd-btn rd-btn--ghost"><i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}</a>
                                @if ($canEdit)
                                <form method="POST" action="{{ route('admin.roles.destroy', $role) }}" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            data-confirm="Delete the “{{ $role->name }}” admin role?"
                                            data-confirm-title="Delete admin role"
                                            data-confirm-action="Delete role"
                                            @if ($role->users_count > 0) data-confirm-require="{{ $role->name }}" @endif
                                            data-confirm-effects="{{ json_encode(array_values(array_filter([
                                                $role->users_count === 1
                                                    ? '1 account stops being an administrator here, unless another role of theirs grants access.'
                                                    : ($role->users_count > 1
                                                        ? $role->users_count.' accounts stop being administrators here, unless another role of theirs grants access.'
                                                        : null),
                                                'Their accounts, devices and client sign-ins are not touched.',
                                            ]))) }}"
                                            aria-label="Delete the {{ $role->name }} admin role" title="Delete role"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-shield-user-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No admin roles yet</p>
                                <p class="rd-empty__body">Create a role to delegate administrative access.</p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $roles])
    </div>
@endsection
