@extends('layouts.admin')
@section('title', 'Sign-in history')

@section('content')
    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.audit.logins'])
            <p class="rd-page-header__eyebrow">Read-only history</p>
            <h1 class="rd-page-header__title">Sign-in history</h1>
            <p class="rd-page-header__description">Every console and client sign-in attempt, successful or failed, with its method, source address, and device.</p>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-toolbar">
            <form method="GET" action="{{ route('admin.audit.logins') }}" class="rd-toolbar__group">
                <label class="visually-hidden" for="login-log-search">Search login logs</label>
                <input class="rd-input rd-toolbar__search" id="login-log-search" type="search" name="q" value="{{ $q }}" placeholder="Search name / client / device / ip">
                <label class="visually-hidden" for="login-log-status">Result</label>
                <select class="rd-select rd-toolbar__control" id="login-log-status" name="status" onchange="this.form.submit()">
                    <option value="">All results</option>
                    <option value="success" @selected($status === 'success')>Succeeded</option>
                    <option value="failure" @selected($status === 'failure')>Failed</option>
                </select>
                <button class="rd-btn rd-btn--ghost" type="submit"><i class="ri-search-line" aria-hidden="true"></i> Search</button>
                <a class="rd-btn rd-btn--ghost" href="{{ route('admin.audit.logins.export', request()->query()) }}"><i class="ri-download-2-line" aria-hidden="true"></i> Export CSV</a>
                @if (filled($q) || filled($status))
                    <a class="rd-btn rd-btn--ghost" href="{{ route('admin.audit.logins') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="rd-table-wrap" role="region" aria-label="Login logs" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Result</th>
                        <th>User</th>
                        <th>Method</th>
                        <th>Client</th>
                        <th>Device</th>
                        <th>Platform</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td class="rd-muted rd-mono">{{ $log->created_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                        <td>
                            @if ($log->succeeded())
                                <span class="rd-badge rd-badge--success">Success</span>
                            @else
                                <span class="rd-badge rd-badge--danger">Failed</span>
                                @if ($log->failure_reason)
                                    <span class="rd-muted rd-mono">{{ $log->failure_reason }}</span>
                                @endif
                            @endif
                        </td>
                        <td>
                            <span class="rd-table__primary">{{ $log->user->username ?? ($log->username ?: '—') }}</span>
                            @if ($log->user && $log->username && $log->username !== $log->user->username)
                                <span class="rd-muted" title="Name entered at sign-in">{{ $log->username }}</span>
                            @endif
                        </td>
                        <td><span class="rd-badge rd-badge--muted">{{ $log->method ?: $log->type }}</span></td>
                        <td class="rd-muted">{{ $log->client ?: '—' }}</td>
                        <td class="rd-muted rd-mono">{{ $log->device_id ?: '—' }}</td>
                        <td class="rd-muted" title="{{ $log->user_agent }}">{{ $log->platform ?: '—' }}</td>
                        <td class="rd-muted rd-mono">{{ $log->ip ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8"><div class="rd-empty"><i class="rd-empty__icon ri-login-box-line" aria-hidden="true"></i><p class="rd-empty__title">No login logs</p><p class="rd-empty__body">Sign-in attempts will appear here.</p></div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $logs])
    </div>
@endsection
