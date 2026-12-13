@extends('layouts.admin')
@section('title', 'Control roles')

@php
    use App\Models\ControlRole;
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.access-rules.index'])
            <p class="rd-page-header__eyebrow">People / Connection rules</p>
            <h1 class="rd-page-header__title">Control roles</h1>
            <p class="rd-page-header__description">Named in-session permission sets. Attach one to an allow rule to record what a granted session may do.</p>
        </div>
        <div class="rd-page-header__actions rd-actions--wrap">
            <a href="{{ route('admin.access-rules.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-arrow-left-line" aria-hidden="true"></i> Connection rules</a>
            @if ($canEdit)
                <a href="{{ route('admin.control-roles.create') }}" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> New control role</a>
            @endif
        </div>
    </header>

    @unless (ControlRole::ENFORCED)
        <div class="rd-callout rd-callout--warning">
            <i class="ri-error-warning-line" aria-hidden="true"></i>
            <div>
                <strong>Not enforced yet.</strong>
                {{ ControlRole::enforcementNotice() }}
                Device-wide equivalents stay available today through
                <a href="{{ route('admin.strategies.index') }}">device policies (strategies)</a>.
            </div>
        </div>
    @endunless

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Control roles" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Grants</th>
                        <th>Used by rules</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($roles as $role)
                    <tr>
                        <td>
                            <span class="rd-table__primary">{{ $role->name }}</span>
                            @if ($role->note)
                                <span class="rd-help">{{ $role->note }}</span>
                            @endif
                        </td>
                        <td>
                            @forelse ($role->grantedCapabilities() as $capability)
                                <span class="rd-badge rd-badge--muted">{{ ControlRole::CAPABILITIES[$capability] ?? $capability }}</span>
                            @empty
                                <span class="rd-muted">Nothing</span>
                            @endforelse
                        </td>
                        <td class="rd-muted">{{ $role->access_rules_count }}</td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <a href="{{ route('admin.control-roles.edit', $role) }}" class="rd-btn rd-btn--ghost">
                                    <i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}
                                </a>
                                @if ($canEdit)
                                    <form method="POST" action="{{ route('admin.control-roles.destroy', $role) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-btn rd-btn--danger"
                                                data-confirm="Delete the control role '{{ $role->name }}'? Rules that use it keep their access decision."
                                                aria-label="Delete control role {{ $role->name }}" title="Delete control role">
                                            <i class="ri-delete-bin-line" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-shield-star-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No control roles yet</p>
                                <p class="rd-empty__body">Create one to record what an allow rule should permit in a session.</p>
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
