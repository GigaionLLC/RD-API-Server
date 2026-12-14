@extends('layouts.me')
@section('title', 'My devices')

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-breadcrumb" aria-label="Breadcrumb">{{ \App\Support\MeMenu::trail('me.devices.index') }}</div>
            <p class="rd-page-header__eyebrow">Account</p>
            <h1 class="rd-page-header__title">My devices</h1>
            <p class="rd-page-header__description">{{ $devices->total() }} {{ $devices->total() === 1 ? 'device is' : 'devices are' }} registered to this account. An administrator assigns devices, groups, and strategies.</p>
        </div>
    </header>

    <div class="rd-toolbar">
        <form method="GET" action="{{ route('me.devices.index') }}" class="rd-toolbar__group" role="search">
            <div class="rd-toolbar__search">
                <label class="rd-label" for="device-q">Find a device</label>
                <input class="rd-input" id="device-q" name="q" type="search" value="{{ $q }}"
                       placeholder="Alias, hostname, or ID" autocomplete="off">
            </div>
            <div class="rd-toolbar__control">
                <button type="submit" class="rd-btn rd-btn--ghost">
                    <i class="ri-search-line" aria-hidden="true"></i> Search
                </button>
            </div>
            @if ($q !== '')
                <div class="rd-toolbar__control">
                    <a class="rd-btn rd-btn--ghost" href="{{ route('me.devices.index') }}">Clear</a>
                </div>
            @endif
        </form>
    </div>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="My devices" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Device</th><th>RustDesk ID</th><th>Status</th><th>Last seen</th>
                        <th>System</th><th>Version</th><th class="rd-table__actions">Alias</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($devices as $device)
                    @php $aliasId = 'alias-'.$device->id; @endphp
                    <tr>
                        <td>
                            <span class="rd-table__primary">{{ $device->alias ?: ($device->hostname ?: $device->rustdesk_id) }}</span>
                            @if ($device->alias && $device->hostname)
                                <span class="rd-muted">{{ $device->hostname }}</span>
                            @endif
                        </td>
                        <td>
                            <span class="rd-code">{{ $device->rustdesk_id }}</span>
                            <button type="button" class="rd-icon-btn" data-copy-text="{{ $device->rustdesk_id }}"
                                    aria-label="Copy RustDesk ID {{ $device->rustdesk_id }}" title="Copy ID">
                                <i class="ri-file-copy-line" aria-hidden="true"></i>
                            </button>
                        </td>
                        <td>
                            @if ($device->is_online)
                                <span class="rd-badge rd-badge--online"><span class="dot"></span> Online</span>
                            @else
                                <span class="rd-badge rd-badge--offline"><span class="dot"></span> Offline</span>
                            @endif
                        </td>
                        <td class="rd-muted">{{ $device->last_online_at?->diffForHumans() ?? 'Never' }}</td>
                        <td class="rd-muted">{{ $device->os ?: '—' }}</td>
                        <td class="rd-muted rd-mono">{{ $device->version ?: '—' }}</td>
                        <td class="rd-table__actions">
                            <form method="POST" action="{{ route('me.devices.update', ['device' => $device->id]) }}"
                                  class="rd-actions">
                                @csrf
                                @method('PUT')
                                <label class="rd-sr-only" for="{{ $aliasId }}">Alias for {{ $device->rustdesk_id }}</label>
                                <input class="rd-input" id="{{ $aliasId }}" name="alias" type="text" maxlength="255"
                                       value="{{ $device->alias }}" placeholder="Alias">
                                <button type="submit" class="rd-btn rd-btn--ghost">
                                    <i class="ri-save-line" aria-hidden="true"></i> Save
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-computer-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">{{ $q !== '' ? 'No device matches that search' : 'No devices yet' }}</p>
                                <p class="rd-empty__body">
                                    @if ($q !== '')
                                        Try a different alias, hostname, or ID.
                                    @else
                                        A device appears here once it registers with this account. Install the client and sign in.
                                    @endif
                                </p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $devices->links('admin.partials.pagination') }}
    </div>
@endsection
