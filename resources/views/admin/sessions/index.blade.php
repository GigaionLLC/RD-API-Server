@extends('layouts.admin')
@section('title', 'Active sessions')

@php
    $connTypes = \App\Models\AuditConn::CONNECTION_TYPES;
    $canDisconnect = auth()->user()->hasPermission('sessions.edit');
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.sessions.index'])
            <p class="rd-page-header__eyebrow">Devices</p>
            <h1 class="rd-page-header__title">Active sessions</h1>
            <p class="rd-page-header__description" id="sessionsSummary">{{ $sessions->total() }} open {{ $sessions->total() === 1 ? 'connection' : 'connections' }} currently reported by the audit stream.</p>
            <p class="rd-live" id="sessionsLive" data-live-state="live" role="status" aria-live="off">
                <span class="rd-live__dot" aria-hidden="true"></span>
                <span class="rd-live__text">Live</span>
            </p>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Live sessions" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr><th>Device</th><th>Controller</th><th>IP</th><th>Type</th><th>Started</th><th class="rd-table__actions">Action</th></tr>
                </thead>
                <tbody id="sessionsBody">
                @forelse ($sessions as $s)
                    <tr data-session-key="{{ $s->peer_id }}:{{ $s->conn_id }}">
                        <td><span class="rd-table__primary">{{ $hostnames[$s->peer_id] ?? $s->peer_id }}</span></td>
                        <td>{{ $s->from_name ?: ($s->from_peer ?: '—') }}</td>
                        <td class="rd-muted rd-mono">{{ $s->ip ?: '—' }}</td>
                        <td>{{ $connTypes[$s->type] ?? ('Type '.$s->type) }}</td>
                        <td class="rd-muted">{{ $s->created_at?->diffForHumans() ?? '—' }}</td>
                        <td class="rd-table__actions">
                            @if ($canDisconnect)
                                <form method="POST" action="{{ route('admin.sessions.disconnect') }}" class="m-0">
                                    @csrf
                                    <input type="hidden" name="peer_id" value="{{ $s->peer_id }}">
                                    <input type="hidden" name="conn_id" value="{{ $s->conn_id }}">
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            data-confirm="Force-disconnect this session? It will drop on the device's next heartbeat.">
                                        <i class="ri-shut-down-line" aria-hidden="true"></i> Disconnect
                                    </button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="rd-empty"><i class="rd-empty__icon ri-remote-control-line" aria-hidden="true"></i><p class="rd-empty__title">No active sessions</p><p class="rd-empty__body">Open connections appear here from the audit stream.</p></div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $sessions->links('admin.partials.pagination') }}
    </div>

    {{-- Row markup for the polled refresh. The initial render above has to be readable without
         JavaScript, so the same structure appears twice; keep them in step. The cells are filled
         with .text() (never .html()), so a hostname cannot become markup. --}}
    <template id="sessionRow">
        <tr>
            <td><span class="rd-table__primary" data-field="host"></span></td>
            <td data-field="from"></td>
            <td class="rd-muted rd-mono" data-field="ip"></td>
            <td data-field="type"></td>
            <td class="rd-muted" data-field="started"></td>
            <td class="rd-table__actions" data-field="action">
                <form method="POST" action="{{ route('admin.sessions.disconnect') }}" class="m-0">
                    @csrf
                    <input type="hidden" name="peer_id" value="">
                    <input type="hidden" name="conn_id" value="">
                    <button type="submit" class="rd-btn rd-btn--danger"
                            data-confirm="Force-disconnect this session? It will drop on the device's next heartbeat.">
                        <i class="ri-shut-down-line" aria-hidden="true"></i> Disconnect
                    </button>
                </form>
            </td>
        </tr>
    </template>

    <template id="sessionEmpty">
        <tr><td colspan="6"><div class="rd-empty"><i class="rd-empty__icon ri-remote-control-line" aria-hidden="true"></i><p class="rd-empty__title">No active sessions</p><p class="rd-empty__body">Open connections appear here from the audit stream.</p></div></td></tr>
    </template>
@endsection

@push('scripts')
<script>
    $(function () {
        var $body = $('#sessionsBody');
        var rowTemplate = document.getElementById('sessionRow');
        var emptyTemplate = document.getElementById('sessionEmpty');

        // Identifies what is on screen now, so a poll that returns the same sessions does not
        // touch the DOM at all (no flicker, no lost focus on a Disconnect button).
        function domSignature() {
            return $body.find('tr[data-session-key]').map(function () {
                return $(this).attr('data-session-key');
            }).get().join(',');
        }

        function rebuild(rows, canDisconnect) {
            $body.empty();

            if (!rows.length) {
                $body.append(emptyTemplate.content.cloneNode(true));
                return;
            }

            $.each(rows, function (_, row) {
                var $row = $(rowTemplate.content.cloneNode(true)).find('tr');
                $row.attr('data-session-key', row.peer_id + ':' + row.conn_id);
                $row.find('[data-field="host"]').text(row.host);
                $row.find('[data-field="from"]').text(row.from);
                $row.find('[data-field="ip"]').text(row.ip);
                $row.find('[data-field="type"]').text(row.type);
                $row.find('[data-field="started"]').text(row.started);

                var $action = $row.find('[data-field="action"]');
                if (canDisconnect) {
                    $action.find('input[name="peer_id"]').val(row.peer_id);
                    $action.find('input[name="conn_id"]').val(row.conn_id);
                } else {
                    $action.remove();
                }

                $body.append($row);
            });
        }

        RD.livePoll({
            url: @json(route('admin.sessions.live', request()->only('page'))),
            status: '#sessionsLive',
            onData: function (data) {
                var rows = data.rows || [];
                var total = data.total || 0;

                $('#sessionsSummary').text(total + (total === 1
                    ? ' open connection currently reported by the audit stream.'
                    : ' open connections currently reported by the audit stream.'));

                var signature = $.map(rows, function (row) {
                    return row.peer_id + ':' + row.conn_id;
                }).join(',');

                if (signature !== domSignature()) {
                    rebuild(rows, Boolean(data.can_disconnect));
                }
            }
        });
    });
</script>
@endpush
