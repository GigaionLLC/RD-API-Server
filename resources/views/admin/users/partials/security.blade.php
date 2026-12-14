{{--
    How this account gets in: browser sessions, client tokens, federated identities, second factor.
    Rendered inside the edit page's two-column grid. Every action posts to UserSecurityController,
    which re-checks users.edit, the actor's scope, and the full-administrator rule for privileged
    accounts; nothing here is the only guard.
--}}
<div class="rd-card rd-card--quiet" id="security">
    <div class="rd-card__header">
        <h2 class="rd-card__title">Console sessions</h2>
        @if ($security['sessionsInDatabase'] && $security['sessions']->isNotEmpty())
            <form method="POST" action="{{ route('admin.users.sessions.destroy-all', $user) }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="rd-btn rd-btn--ghost"
                        data-confirm="End every console session on {{ $user->username }}? Those browsers are signed out on their next request."
                        data-confirm-title="End all sessions" data-confirm-action="End sessions">
                    <i class="ri-logout-box-r-line" aria-hidden="true"></i> End all
                </button>
            </form>
        @endif
    </div>
    <div class="rd-card__body">
        @if (! $security['sessionsInDatabase'])
            <div class="rd-callout rd-callout--info" role="status">
                <i class="ri-information-line" aria-hidden="true"></i>
                <p>Sessions are not stored in the database (SESSION_DRIVER), so this console cannot list
                    or end individual browser sessions. Anything that rotates the password or credential
                    version still signs them out.</p>
            </div>
        @elseif ($security['sessions']->isEmpty())
            <p class="rd-muted">No stored browser session. The account is signed out of the console.</p>
        @else
            <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Console sessions">
                <table class="rd-table">
                    <thead>
                        <tr><th>Signed in from</th><th>Client</th><th>Last activity</th><th><span class="visually-hidden">Actions</span></th></tr>
                    </thead>
                    <tbody>
                    @foreach ($security['sessions'] as $browserSession)
                        <tr>
                            <td class="rd-mono">
                                {{ $browserSession->ip_address ?: '—' }}
                                @if ((string) $browserSession->id === $security['currentSessionId'])
                                    <span class="rd-badge rd-badge--online">this browser</span>
                                @endif
                            </td>
                            <td class="rd-muted">{{ \Illuminate\Support\Str::limit((string) $browserSession->user_agent, 60) ?: '—' }}</td>
                            <td class="rd-muted">{{ \Illuminate\Support\Carbon::createFromTimestamp((int) $browserSession->last_activity)->diffForHumans() }}</td>
                            <td>
                                @if ($security['canManage'])
                                    <form method="POST" action="{{ route('admin.users.sessions.destroy', ['user' => $user, 'session' => $browserSession->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-icon-btn rd-icon-btn--danger"
                                                aria-label="End session from {{ $browserSession->ip_address ?: 'unknown address' }}"
                                                title="End this session"
                                                data-confirm="End this console session? If it is the one you are using, you will be signed out too.">
                                            <i class="ri-logout-box-r-line" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

<div class="rd-card rd-card--quiet">
    <div class="rd-card__header">
        <h2 class="rd-card__title">Client tokens</h2>
        @if ($security['canManage'] && $security['tokens']->contains(fn ($token) => (int) $token->status === \App\Models\AuthToken::STATUS_ACTIVE))
            <form method="POST" action="{{ route('admin.users.tokens.destroy-all', $user) }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="rd-btn rd-btn--ghost"
                        data-confirm="Revoke every active client token of {{ $user->username }}? Those devices must authenticate again."
                        data-confirm-title="Revoke all tokens" data-confirm-action="Revoke tokens">
                    <i class="ri-link-unlink" aria-hidden="true"></i> Revoke all
                </button>
            </form>
        @endif
    </div>
    <div class="rd-card__body">
        @if ($security['tokens']->isEmpty())
            <p class="rd-muted">No RustDesk client has signed in as this account.</p>
        @else
            <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Client tokens">
                <table class="rd-table">
                    <thead>
                        <tr><th>Device</th><th>Status</th><th>Last used</th><th><span class="visually-hidden">Actions</span></th></tr>
                    </thead>
                    <tbody>
                    @foreach ($security['tokens'] as $clientToken)
                        @php($isActive = (int) $clientToken->status === \App\Models\AuthToken::STATUS_ACTIVE)
                        <tr>
                            <td>
                                <span class="rd-table__primary rd-mono">{{ $clientToken->rustdesk_id ?: '—' }}</span>
                                <span class="rd-table__meta">{{ $clientToken->device_name ?: $clientToken->device_os ?: '—' }}</span>
                            </td>
                            <td>
                                <span class="rd-badge rd-badge--{{ $isActive ? 'online' : 'offline' }}">{{ $isActive ? 'Active' : 'Revoked' }}</span>
                                @if ($clientToken->expires_at !== null)
                                    <span class="rd-table__meta">expires {{ $clientToken->expires_at->toDateString() }}</span>
                                @endif
                            </td>
                            <td class="rd-muted">{{ $clientToken->last_used_at?->diffForHumans() ?? 'never' }}</td>
                            <td>
                                @if ($security['canManage'] && $isActive)
                                    <form method="POST" action="{{ route('admin.users.tokens.destroy', ['user' => $user, 'token' => $clientToken->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-icon-btn rd-icon-btn--danger"
                                                aria-label="Revoke the token for {{ $clientToken->rustdesk_id ?: 'this device' }}"
                                                title="Revoke this token"
                                                data-confirm="Revoke this client token? That device is signed out on its next request.">
                                            <i class="ri-link-unlink" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <p class="rd-help">Only a digest of each token is stored, so the value itself cannot be shown or recovered.</p>
        @endif
    </div>
</div>

<div class="rd-card rd-card--quiet">
    <div class="rd-card__header">
        <h2 class="rd-card__title">Two-factor authentication</h2>
    </div>
    <div class="rd-card__body rd-stack rd-stack--md">
        @if ($hasActiveTotp)
            <p><span class="rd-badge rd-badge--online"><i class="ri-shield-check-line" aria-hidden="true"></i> Authenticator app enrolled</span></p>
        @elseif ($user->two_factor_enabled || $user->two_factor_secret !== null)
            <p><span class="rd-badge rd-badge--warning">Two-factor state is incomplete</span> The account has factor data without a usable authenticator.</p>
        @elseif ($user->login_verify === \App\Models\User::LOGIN_VERIFY_EMAIL)
            <p class="rd-muted">No authenticator app. Sign-in verification uses an email code, which this action leaves alone.</p>
        @else
            <p class="rd-muted">No second factor. The account can enrol an authenticator app from its personal two-factor settings.</p>
        @endif

        @if ($security['isProtected'])
            <div class="rd-callout rd-callout--info" role="status">
                <i class="ri-lock-line" aria-hidden="true"></i>
                <p>The break-glass administrator keeps its second factor. Remove it from a shell with
                    <code>php artisan rustdesk:admin:reset {{ $user->username }} --clear-2fa</code>, which also
                    records who did it.</p>
            </div>
        @elseif ($security['canManage'] && ($hasActiveTotp || $user->two_factor_enabled || $user->two_factor_secret !== null || $user->two_factor_confirmed_at !== null || $user->two_factor_recovery_codes !== null))
            <form method="POST" action="{{ route('admin.users.two-factor.reset', $user) }}">
                @csrf
                <button type="submit" class="rd-btn rd-btn--danger"
                        data-confirm="Remove the authenticator enrollment and recovery codes of {{ $user->username }}? The account signs in with its password alone until it enrols again. This is recorded in the console audit log."
                        data-confirm-title="Reset two-factor" data-confirm-action="Reset two-factor">
                    <i class="ri-shield-keyhole-line" aria-hidden="true"></i> Reset two-factor
                </button>
            </form>
            <p class="rd-help">Recovery path for a lost authenticator. Email verification, the password, and existing sessions are untouched.</p>
        @endif
    </div>
</div>

<div class="rd-card rd-card--quiet">
    <div class="rd-card__header">
        <h2 class="rd-card__title">Linked identities</h2>
    </div>
    <div class="rd-card__body rd-stack rd-stack--md">
        @if ($security['ldapIdentities']->isEmpty() && $security['ssoIdentities']->isEmpty())
            <p class="rd-muted">No LDAP or SSO identity is linked. The account signs in with its local password.</p>
        @else
            <ul class="rd-stack rd-stack--sm list-unstyled mb-0">
                @foreach ($security['ldapIdentities'] as $ldapIdentity)
                    <li class="rd-actions">
                        <span><i class="ri-server-line" aria-hidden="true"></i> LDAP <span class="rd-mono">{{ $ldapIdentity->provider }}</span></span>
                        @if ($security['canManage'])
                            <form method="POST" action="{{ route('admin.users.identities.destroy', ['user' => $user, 'kind' => 'ldap', 'identity' => $ldapIdentity->id]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="rd-btn rd-btn--ghost"
                                        data-confirm="Unlink this LDAP identity? Its owner can no longer sign in to this account through LDAP."
                                        data-confirm-title="Unlink identity" data-confirm-action="Unlink">
                                    <i class="ri-link-unlink" aria-hidden="true"></i> Unlink
                                </button>
                            </form>
                        @endif
                    </li>
                @endforeach
                @foreach ($security['ssoIdentities'] as $ssoIdentity)
                    <li class="rd-actions">
                        <span>
                            <i class="ri-openai-line" aria-hidden="true"></i> SSO
                            <span class="rd-mono">{{ $ssoIdentity->op }}</span>
                            {{ $ssoIdentity->name ?: $ssoIdentity->username }}
                        </span>
                        @if ($security['canManage'])
                            <form method="POST" action="{{ route('admin.users.identities.destroy', ['user' => $user, 'kind' => 'sso', 'identity' => $ssoIdentity->id]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="rd-btn rd-btn--ghost"
                                        data-confirm="Unlink this SSO identity? Its owner can no longer sign in to this account through that provider."
                                        data-confirm-title="Unlink identity" data-confirm-action="Unlink">
                                    <i class="ri-link-unlink" aria-hidden="true"></i> Unlink
                                </button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($security['canManage'])
                <p class="rd-help">
                    Unlinking the last identity is how a stuck federated account becomes recoverable: set a local
                    password once no identity is linked. An account that requires SSO refuses the last unlink.
                </p>
            @endif
        @endif
    </div>
</div>
