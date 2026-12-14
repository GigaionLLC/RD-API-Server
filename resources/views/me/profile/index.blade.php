@extends('layouts.me')
@section('title', 'Profile & security')

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-breadcrumb" aria-label="Breadcrumb">{{ \App\Support\MeMenu::trail('me.index') }}</div>
            <p class="rd-page-header__eyebrow">Account</p>
            <h1 class="rd-page-header__title">Profile &amp; security</h1>
            <p class="rd-page-header__description">Your sign-in details, password, and second factor. These settings protect this account only.</p>
        </div>
    </header>

    <div class="rd-form-grid rd-form-grid--2">
        <div class="rd-card">
            <div class="rd-card__header">
                <h2 class="rd-card__title"><i class="ri-account-circle-line" aria-hidden="true"></i> Account</h2>
            </div>
            <div class="rd-card__body rd-stack rd-stack--md">
                <div class="rd-field">
                    <span class="rd-label">Username</span>
                    <p class="rd-mono">{{ $user->username }}</p>
                </div>
                <div class="rd-field">
                    <span class="rd-label">Display name</span>
                    <p>{{ $user->display_name ?: '—' }}</p>
                </div>
                <div class="rd-field">
                    <span class="rd-label">Email</span>
                    <p>{{ $user->email ?: '—' }}</p>
                </div>
                <div class="rd-field">
                    <span class="rd-label">Role</span>
                    <p>
                        @if ($user->is_admin || $user->adminRoles()->exists())
                            <span class="rd-badge rd-badge--info"><span class="dot"></span> Administrator</span>
                        @else
                            <span class="rd-badge rd-badge--muted"><span class="dot"></span> Standard account</span>
                        @endif
                    </p>
                </div>
                @if ($user->last_login_at)
                    <p class="rd-muted">
                        Last sign-in {{ $user->last_login_at->diffForHumans() }}
                        @if ($user->last_login_ip) from <span class="rd-mono">{{ $user->last_login_ip }}</span> @endif
                    </p>
                @endif
            </div>
        </div>

        <div class="rd-card">
            <div class="rd-card__header">
                <h2 class="rd-card__title"><i class="ri-shield-keyhole-line" aria-hidden="true"></i> Two-factor authentication</h2>
            </div>
            <div class="rd-card__body rd-stack rd-stack--md">
                <p>
                    @if ($user->hasActiveTotp())
                        <span class="rd-badge rd-badge--online"><span class="dot"></span> Enabled</span>
                    @else
                        <span class="rd-badge rd-badge--muted"><span class="dot"></span> Disabled</span>
                    @endif
                </p>
                <p class="rd-muted">
                    A time-based one-time code protects password-based sign-ins to this account and to the
                    RustDesk client. Enabling, replacing, or removing it happens on the two-factor page.
                </p>
                <div class="rd-actions">
                    <a class="rd-btn rd-btn--primary" href="{{ route('me.two-factor.show') }}">
                        <i class="ri-key-2-line" aria-hidden="true"></i> Manage two-factor
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="rd-card">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-lock-password-line" aria-hidden="true"></i> Password</h2>
        </div>
        <div class="rd-card__body rd-stack rd-stack--md">
            @if (! $canChangePassword)
                <div class="rd-callout rd-callout--info" role="status">
                    <i class="ri-information-line" aria-hidden="true"></i>
                    <div>
                        <strong>Your password is managed elsewhere.</strong>
                        This account signs in through a linked LDAP or SSO identity, so a local password
                        cannot be set here. Change it at the identity provider, or ask an administrator
                        to unlink the identity first.
                    </div>
                </div>
            @else
                <p class="rd-muted">
                    Changing your password signs out every other browser session, every RustDesk client
                    signed in with this account, and any API key or pending reset link issued for it.
                    This tab stays signed in.
                </p>
                <form method="POST" action="{{ route('me.password.update') }}" class="rd-stack rd-stack--md">
                    @csrf
                    <div class="rd-field">
                        <label class="rd-label" for="current_password">Current password</label>
                        <input class="rd-input" id="current_password" name="current_password" type="password"
                               autocomplete="current-password" required
                               @error('current_password') aria-invalid="true" aria-describedby="current_password-error" @enderror>
                        @error('current_password')<span class="rd-help rd-help--error" id="current_password-error">{{ $message }}</span>@enderror
                    </div>
                    <div class="rd-form-grid rd-form-grid--2">
                        <div class="rd-field">
                            <label class="rd-label" for="password">New password</label>
                            <input class="rd-input" id="password" name="password" type="password"
                                   autocomplete="new-password" required
                                   minlength="{{ \App\Support\AccountPasswordPolicy::MIN_LENGTH }}"
                                   maxlength="{{ \App\Support\AccountPasswordPolicy::MAX_LENGTH }}"
                                   aria-describedby="password-help @error('password') password-error @enderror"
                                   @error('password') aria-invalid="true" @enderror>
                            <span class="rd-help" id="password-help">At least {{ \App\Support\AccountPasswordPolicy::MIN_LENGTH }} characters.</span>
                            @error('password')<span class="rd-help rd-help--error" id="password-error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="password_confirmation">Confirm new password</label>
                            <input class="rd-input" id="password_confirmation" name="password_confirmation" type="password"
                                   autocomplete="new-password" required
                                   minlength="{{ \App\Support\AccountPasswordPolicy::MIN_LENGTH }}"
                                   maxlength="{{ \App\Support\AccountPasswordPolicy::MAX_LENGTH }}">
                        </div>
                    </div>
                    <div class="rd-actions">
                        <button type="submit" class="rd-btn rd-btn--primary" data-confirm="Change your password? Every other session and RustDesk client signed in with this account will be signed out.">
                            <i class="ri-save-line" aria-hidden="true"></i> Change password
                        </button>
                    </div>
                </form>
            @endif
        </div>
    </div>

    <div class="rd-card">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-links-line" aria-hidden="true"></i> Linked identities</h2>
        </div>
        <div class="rd-card__body rd-stack rd-stack--md">
            @if ($ldapIdentities->isEmpty() && $ssoIdentities->isEmpty())
                <div class="rd-empty">
                    <i class="rd-empty__icon ri-links-line" aria-hidden="true"></i>
                    <p class="rd-empty__title">No linked identities</p>
                    <p class="rd-empty__body">This account signs in with its local password only.</p>
                </div>
            @else
                <div class="rd-table-wrap" role="region" aria-label="Linked identities" tabindex="0">
                    <table class="rd-table">
                        <thead>
                            <tr><th>Provider</th><th>Type</th><th>Subject</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                        @foreach ($ldapIdentities as $identity)
                            <tr>
                                <td><span class="rd-table__primary">{{ $identity->provider }}</span></td>
                                <td>LDAP / Active Directory</td>
                                <td class="rd-muted rd-mono">Linked</td>
                                <td><span class="rd-badge rd-badge--info"><span class="dot"></span> Active</span></td>
                            </tr>
                        @endforeach
                        @foreach ($ssoIdentities as $identity)
                            <tr>
                                <td><span class="rd-table__primary">{{ ucfirst($identity->op) }}</span></td>
                                <td>SSO / OIDC</td>
                                <td class="rd-muted">
                                    {{ $identity->username ?: '—' }}
                                    @if ($identity->email)
                                        <span class="rd-mono">{{ $identity->email }}</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($identity->verified_email)
                                        <span class="rd-badge rd-badge--success"><span class="dot"></span> Verified</span>
                                    @else
                                        <span class="rd-badge rd-badge--muted"><span class="dot"></span> Unverified</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="rd-muted">Identities are managed by an administrator. Ask them to unlink one if it should no longer sign in to this account.</p>
            @endif
        </div>
    </div>
@endsection
