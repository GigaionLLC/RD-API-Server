@extends('layouts.admin')
@section('title', 'Single sign-on')
@php($canEdit = (bool) auth()->user()->is_admin)

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.oauth-providers.index'])
            <p class="rd-page-header__eyebrow">Sign-in</p>
            <h1 class="rd-page-header__title">Single sign-on</h1>
            <p class="rd-page-header__description">The external identity providers people can sign in with. One provider entry holds the credentials this server uses and the rules for accounts it creates or links.</p>
        </div>
        @if ($canEdit)
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.oauth-providers.create') }}" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> New provider</a>
        </div>
        @endif
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="OAuth and OIDC providers" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Key (op)</th>
                        <th>Type</th>
                        <th>Client ID</th>
                        <th>Auto-register</th>
                        <th>Status</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($providers as $provider)
                    <tr>
                        <td><span class="rd-table__primary">{{ $provider->op }}</span></td>
                        <td><span class="rd-badge rd-badge--muted">{{ $provider->type }}</span></td>
                        <td class="rd-muted rd-mono">{{ $provider->client_id }}</td>
                        <td class="rd-muted">{{ $provider->auto_register ? 'Yes' : 'No' }}</td>
                        <td>
                            @if ($provider->enabled)
                                <span class="rd-badge rd-badge--online"><span class="dot"></span> Enabled</span>
                            @else
                                <span class="rd-badge rd-badge--offline"><span class="dot"></span> Disabled</span>
                            @endif
                        </td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <a href="{{ route('admin.oauth-providers.edit', $provider) }}" class="rd-btn rd-btn--ghost"><i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}</a>
                                @if ($canEdit)
                                <form method="POST" action="{{ route('admin.oauth-providers.destroy', $provider) }}" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            data-confirm="Delete the “{{ $provider->op }}” sign-in provider?"
                                            data-confirm-title="Delete sign-in provider"
                                            data-confirm-action="Delete provider"
                                            data-confirm-require="{{ $provider->op }}"
                                            data-confirm-effects="{{ json_encode([
                                                'Everyone who signed in through it loses that link and must sign in another way.',
                                                'Its client credentials are deleted; the identity provider is not changed.',
                                                'The same provider can be added again later, but the old links do not come back.',
                                            ]) }}"
                                            aria-label="Delete the {{ $provider->op }} sign-in provider" title="Delete provider"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6"><div class="rd-empty"><i class="rd-empty__icon ri-shield-keyhole-line" aria-hidden="true"></i><p class="rd-empty__title">No sign-in providers yet</p><p class="rd-empty__body">Without one, people sign in to the console and the client with a local username and password, an LDAP directory, or a two-factor code. Add OIDC or OAuth to let an identity provider do it.</p>@if ($canEdit)<div class="rd-empty__actions"><a class="rd-btn rd-btn--primary" href="{{ route('admin.oauth-providers.create') }}">Add a sign-in provider</a></div>@endif</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $providers])
    </div>
@endsection
