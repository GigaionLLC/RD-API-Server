@extends('layouts.admin')
@section('title', 'Active sessions')

@php
    $connTypes = [0 => 'Remote Desktop', 1 => 'File Transfer', 2 => 'Port Transfer', 3 => 'View Camera', 4 => 'Terminal'];
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.sessions.index'])
            <p class="rd-page-header__eyebrow">Devices</p>
            <h1 class="rd-page-header__title">Active sessions</h1>
            <p class="rd-page-header__description">{{ $sessions->total() }} remote-control {{ $sessions->total() === 1 ? 'connection is' : 'connections are' }} open right now, according to the audit stream the clients report.</p>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Live sessions" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr><th>Device</th><th>Controller</th><th>IP</th><th>Type</th><th>Started</th><th class="rd-table__actions">Action</th></tr>
                </thead>
                <tbody>
                @forelse ($sessions as $s)
                    <tr>
                        <td><span class="rd-table__primary">{{ $hostnames[$s->peer_id] ?? $s->peer_id }}</span></td>
                        <td>
                            {{ $s->from_name ?: ($s->from_peer ?: '—') }}
                            @if ($operator = $s->browserOperator())
                                <span class="rd-badge rd-badge--info" title="Started from the browser viewer ({{ $s->from_peer }})">
                                    <i class="ri-global-line" aria-hidden="true"></i> Browser · {{ $operator->username }}
                                </span>
                            @endif
                        </td>
                        <td class="rd-muted rd-mono">{{ $s->ip ?: '—' }}</td>
                        <td>{{ $connTypes[$s->type] ?? ('Type '.$s->type) }}</td>
                        <td class="rd-muted">{{ $s->created_at?->diffForHumans() ?? '—' }}</td>
                        <td class="rd-table__actions">
                            @if (auth()->user()->hasPermission('sessions.edit'))
                                <form method="POST" action="{{ route('admin.sessions.disconnect') }}" class="m-0">
                                    @csrf
                                    <input type="hidden" name="peer_id" value="{{ $s->peer_id }}">
                                    <input type="hidden" name="conn_id" value="{{ $s->conn_id }}">
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            data-confirm="Force-disconnect the session from peer {{ $s->peer_id }}?"
                                            data-confirm-title="Force-disconnect"
                                            data-confirm-action="Disconnect"
                                            data-confirm-effects="{{ json_encode([
                                                'The session drops on the device\'s next heartbeat, which can take a few seconds.',
                                                'Anyone using it is cut off and has to start a new session.',
                                                'The disconnect is written to the connection history.',
                                            ]) }}">
                                        <i class="ri-shut-down-line" aria-hidden="true"></i> Disconnect
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="rd-empty"><i class="rd-empty__icon ri-remote-control-line" aria-hidden="true"></i><p class="rd-empty__title">No session is open</p><p class="rd-empty__body">A session appears here while a RustDesk client is connected to a device through this server. When the connection closes it moves to Connection history.</p><div class="rd-empty__actions"><a class="rd-btn rd-btn--ghost" href="{{ route('admin.audit.connections') }}">Open connection history</a></div></div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $sessions->links('admin.partials.pagination') }}
    </div>
@endsection
