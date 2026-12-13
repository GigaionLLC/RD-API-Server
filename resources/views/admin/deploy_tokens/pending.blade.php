@extends('layouts.admin')
@section('title', 'Waiting for approval')
@php($canEdit = auth()->user()->hasPermission('deploy.edit'))

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.devices.pending'])
            <p class="rd-page-header__eyebrow">Devices</p>
            <h1 class="rd-page-header__title">Waiting for approval</h1>
            <p class="rd-page-header__description">{{ $canEdit ? 'Devices that reported in and are waiting to be let in. Approving lets the client sign in and receive its policy; rejecting deletes it.' : 'Devices that reported in and are waiting to be let in.' }}</p>
        </div>
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.deploy-tokens.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-key-2-line" aria-hidden="true"></i> Install tokens</a>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Pending devices" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>OS</th>
                        <th>Owner</th>
                        <th>Registered</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($devices as $device)
                    <tr>
                        <td>
                            <div class="rd-table__primary">{{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}</div>
                            <div class="rd-table__meta rd-mono">{{ $device->rustdesk_id }}</div>
                        </td>
                        <td class="rd-muted">{{ $device->os ?: '—' }}</td>
                        <td class="rd-muted">{{ $device->user->username ?? '—' }}</td>
                        <td class="rd-muted">{{ $device->created_at?->diffForHumans() ?? '—' }}</td>
                        <td class="rd-table__actions">
                            @if ($canEdit)
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <form method="POST" action="{{ route('admin.devices.approve', $device) }}" class="m-0">
                                    @csrf
                                    @method('PUT')
                                    <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-check-line" aria-hidden="true"></i> Approve</button>
                                </form>
                                <form method="POST" action="{{ route('admin.devices.reject', $device) }}" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            data-confirm="Reject the device “{{ $device->hostname ?: $device->alias ?: $device->rustdesk_id }}”?"
                                            data-confirm-title="Reject device"
                                            data-confirm-action="Reject device"
                                            data-confirm-effects="{{ json_encode([
                                                'The client is deleted, so it must register again from scratch to be let in.',
                                                'Nothing is pushed to it and it can authenticate to nothing on this server in the meantime.',
                                            ]) }}"><i class="ri-close-line" aria-hidden="true"></i> Reject</button>
                                </form>
                            </div>
                            @else
                                <span class="rd-muted">View only</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5"><div class="rd-empty"><i class="rd-empty__icon ri-shield-check-line" aria-hidden="true"></i><p class="rd-empty__title">Nothing is waiting for approval</p><p class="rd-empty__body">A device lands here when a client registers with an install token while "Require approval for new devices" is on. It stays out of the fleet until someone approves it.</p></div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $devices])
    </div>
@endsection
