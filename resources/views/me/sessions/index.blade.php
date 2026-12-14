@extends('layouts.me')
@section('title', 'Sessions & sign-ins')

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-breadcrumb" aria-label="Breadcrumb">{{ \App\Support\MeMenu::trail('me.sessions.index') }}</div>
            <p class="rd-page-header__eyebrow">Account</p>
            <h1 class="rd-page-header__title">Sessions &amp; sign-ins</h1>
            <p class="rd-page-header__description">Browsers signed in to this account and the RustDesk clients holding a token for it. Revoking one signs that client out on its next request.</p>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-window-line" aria-hidden="true"></i> Browser sessions</h2>
            @if (count($consoleSessions) > 1)
                <form method="POST" action="{{ route('me.sessions.console.destroy-others') }}" class="m-0">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rd-btn rd-btn--ghost"
                            data-confirm="Sign out every other browser session of this account? This browser stays signed in.">
                        <i class="ri-logout-circle-r-line" aria-hidden="true"></i> Sign out other sessions
                    </button>
                </form>
            @endif
        </div>

        @if (! $consoleSessionsAvailable)
            <div class="rd-card__body">
                <div class="rd-callout rd-callout--info" role="status">
                    <i class="ri-information-line" aria-hidden="true"></i>
                    <div>
                        <strong>Browser sessions are not listed.</strong>
                        This server stores sessions outside the database, so they cannot be inspected
                        or ended from here. Signing out from each browser, or using the sign-out button
                        in the account menu, still works.
                    </div>
                </div>
            </div>
        @else
            <div class="rd-table-wrap" role="region" aria-label="Browser sessions" tabindex="0">
                <table class="rd-table">
                    <thead>
                        <tr><th>Client</th><th>IP address</th><th>Last active</th><th class="rd-table__actions">Action</th></tr>
                    </thead>
                    <tbody>
                    @forelse ($consoleSessions as $session)
                        <tr>
                            <td>
                                <span class="rd-table__primary">{{ $session['agent'] }}</span>
                                @if ($session['current'])
                                    <span class="rd-badge rd-badge--success"><span class="dot"></span> This browser</span>
                                @endif
                                <span class="rd-muted" title="{{ $session['user_agent'] }}">{{ \Illuminate\Support\Str::limit((string) $session['user_agent'], 90) }}</span>
                            </td>
                            <td class="rd-muted rd-mono">{{ $session['ip_address'] ?: '—' }}</td>
                            <td class="rd-muted">{{ \Carbon\Carbon::createFromTimestamp($session['last_activity'])->diffForHumans() }}</td>
                            <td class="rd-table__actions">
                                @if (! $session['current'])
                                    <form method="POST" action="{{ route('me.sessions.console.destroy', ['session' => $session['id']]) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-btn rd-btn--danger"
                                                data-confirm="Sign this browser out of your account?">
                                            <i class="ri-logout-box-r-line" aria-hidden="true"></i> Sign out
                                        </button>
                                    </form>
                                @else
                                    <span class="rd-muted">Current session</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4">
                                <div class="rd-empty">
                                    <i class="rd-empty__icon ri-window-line" aria-hidden="true"></i>
                                    <p class="rd-empty__title">No other sessions</p>
                                    <p class="rd-empty__body">Only the browser you are using now is signed in.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="rd-card rd-card--flush">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-computer-line" aria-hidden="true"></i> RustDesk client sign-ins</h2>
            @if ($clientTokens->isNotEmpty())
                <form method="POST" action="{{ route('me.sessions.client.destroy-all') }}" class="m-0">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="rd-btn rd-btn--danger"
                            data-confirm="Revoke every RustDesk client token for this account? Each of those clients will be signed out and must sign in again.">
                        <i class="ri-shield-cross-line" aria-hidden="true"></i> Revoke all
                    </button>
                </form>
            @endif
        </div>

        <div class="rd-table-wrap" role="region" aria-label="RustDesk client sign-ins" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr><th>Device</th><th>RustDesk ID</th><th>IP address</th><th>Last used</th><th>Expires</th><th class="rd-table__actions">Action</th></tr>
                </thead>
                <tbody>
                @forelse ($clientTokens as $token)
                    <tr>
                        <td>
                            <span class="rd-table__primary">{{ $token->device_name ?: 'Unnamed client' }}</span>
                            <span class="rd-muted">{{ trim(($token->device_os ?: '').' '.($token->device_type ?: '')) ?: 'Platform unknown' }}</span>
                        </td>
                        <td class="rd-mono">{{ $token->rustdesk_id ?: '—' }}</td>
                        <td class="rd-muted rd-mono">{{ $tokenIps[$token->id] ?? '—' }}</td>
                        <td class="rd-muted">{{ $token->last_used_at?->diffForHumans() ?? 'Never' }}</td>
                        <td class="rd-muted">{{ $token->expires_at?->toFormattedDateString() ?? 'No expiry' }}</td>
                        <td class="rd-table__actions">
                            <form method="POST" action="{{ route('me.sessions.client.destroy', ['token' => $token->id]) }}" class="m-0">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="rd-btn rd-btn--danger"
                                        data-confirm="Revoke this client token? That RustDesk client will be signed out on its next request.">
                                    <i class="ri-shield-cross-line" aria-hidden="true"></i> Revoke
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-computer-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No RustDesk clients signed in</p>
                                <p class="rd-empty__body">A client appears here after it signs in with this account.</p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
