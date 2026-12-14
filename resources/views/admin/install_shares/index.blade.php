@extends('layouts.admin')
@section('title', 'Install links')

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.install-shares.index'])
            <p class="rd-page-header__eyebrow">Enrollment</p>
            <h1 class="rd-page-header__title">Install links</h1>
            <p class="rd-page-header__description">
                A link hands these install steps to someone who has no account here. It carries
                only the server's connection details and the client steps — never device, user or
                policy data.
            </p>
        </div>
        <div class="rd-page-header__actions">
            <a href="{{ route('me.install') }}" class="rd-btn rd-btn--ghost"><i class="ri-external-link-line" aria-hidden="true"></i> My install page</a>
        </div>
    </header>

    <div class="rd-stack rd-stack--lg">

        @if ($newUrl)
            <div class="rd-callout rd-callout--success rd-actions rd-align-start">
                <i class="ri-link rd-success" aria-hidden="true"></i>
                <div class="rd-stack rd-stack--sm rd-grow">
                    <strong>New install link</strong>
                    <span class="rd-help">Copy it now — the address is stored hashed and cannot be shown again. Revoke it here if it leaks.</span>
                    <div class="rd-config-output">
                        <div class="rd-config-output__header">
                            <label class="visually-hidden" for="newInstallShareUrl">New install link</label>
                            <button type="button" class="rd-icon-btn rd-copy" data-copy="#newInstallShareUrl" aria-label="Copy the new install link" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                        </div>
                        <textarea class="rd-code-output rd-mono" readonly id="newInstallShareUrl">{{ $newUrl }}</textarea>
                    </div>
                </div>
            </div>
        @endif

        @if (! $enabled)
            <div class="rd-callout rd-callout--warning" role="status">
                <i class="ri-shield-keyhole-line" aria-hidden="true"></i>
                <p>
                    Public install links are <strong>off</strong>. No address opens right now, and a
                    new one cannot be created until sharing is turned on below.
                </p>
            </div>
        @endif

        <section class="rd-card rd-max-w-md" aria-labelledby="share-setting-title">
            <div class="rd-card__header">
                <h2 class="rd-card__title" id="share-setting-title">Public install links</h2>
                <span class="rd-badge rd-badge--{{ $enabled ? 'online' : 'muted' }}">{{ $enabled ? 'On' : 'Off' }}</span>
            </div>
            <div class="rd-card__body rd-stack rd-stack--md">
                <p class="rd-help rd-mb-0">
                    One switch for the whole server. While it is off every link answers 404, so a
                    deployment can prepare links and publish them later.
                </p>
                @if ($canManage)
                    <form method="POST" action="{{ route('admin.install-shares.setting') }}" class="rd-actions">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="enabled" value="{{ $enabled ? '0' : '1' }}">
                        <button type="submit" class="rd-btn {{ $enabled ? 'rd-btn--danger' : 'rd-btn--primary' }}"
                                @if ($enabled) data-confirm="Turn off every public install link? New and existing links will answer 404 until this is on again." @endif>
                            <i class="{{ $enabled ? 'ri-shield-keyhole-line' : 'ri-link' }}" aria-hidden="true"></i>
                            {{ $enabled ? 'Turn sharing off' : 'Turn sharing on' }}
                        </button>
                    </form>
                @else
                    <p class="rd-help rd-mb-0">Only a full administrator can change this switch.</p>
                @endif
            </div>
        </section>

        @if ($canManage)
            <section class="rd-card rd-max-w-md" aria-labelledby="create-share-title">
                <div class="rd-card__header">
                    <h2 class="rd-card__title" id="create-share-title">Create a link</h2>
                </div>
                <div class="rd-card__body rd-stack rd-stack--md">
                    @if ($errors->any())
                        <div class="rd-callout rd-callout--danger rd-actions rd-align-start" role="alert">
                            <i class="ri-error-warning-line rd-danger" aria-hidden="true"></i><span>{{ $errors->first() }}</span>
                        </div>
                    @endif
                    <form method="POST" action="{{ route('admin.install-shares.store') }}">
                        @csrf
                        <div class="rd-form-grid rd-form-grid--2">
                            <div class="rd-field rd-form-grid__full">
                                <label class="rd-label" for="label">Label <span class="rd-muted">(optional)</span></label>
                                <input class="rd-input" id="label" name="label" maxlength="120" value="{{ old('label') }}" placeholder="e.g. Berlin office rollout">
                                <span class="rd-help">Only you see this; it is never shown on the public page.</span>
                            </div>
                            <div class="rd-field">
                                <label class="rd-label" for="lifetime">Expires after</label>
                                <select class="rd-select" id="lifetime" name="lifetime" required>
                                    @foreach ($presets as $key => $preset)
                                        <option value="{{ $key }}" @selected(old('lifetime', $defaultPreset) === $key)>{{ $preset['label'] }}</option>
                                    @endforeach
                                    <option value="{{ $datePreset }}" @selected(old('lifetime') === $datePreset)>On a date…</option>
                                </select>
                                <span class="rd-help">A link always expires; 1 hour to 30 days, or an exact day.</span>
                            </div>
                            <div class="rd-field">
                                <label class="rd-label" for="expires_on">Expires on</label>
                                <input class="rd-input" id="expires_on" name="expires_on" type="date" value="{{ old('expires_on', $defaultDate) }}" max="{{ $maxDate }}">
                                <span class="rd-help">Used when “On a date…” is selected. The link stays usable through that day.</span>
                            </div>
                            <div class="rd-field">
                                <label class="rd-label" for="max_views">Maximum views <span class="rd-muted">(optional)</span></label>
                                <input class="rd-input" id="max_views" name="max_views" type="number" min="1" max="{{ $maxViews }}" value="{{ old('max_views') }}" placeholder="Unlimited">
                                <span class="rd-help">Counted per page open. Leave empty for as many views as the deadline allows.</span>
                            </div>
                            <div class="rd-actions rd-form-grid__full">
                                <button type="submit" class="rd-btn rd-btn--primary" @disabled(! $enabled)><i class="ri-add-line" aria-hidden="true"></i> Create link</button>
                                @unless ($enabled)
                                    <span class="rd-help rd-mb-0">Turn sharing on first.</span>
                                @endunless
                            </div>
                        </div>
                    </form>
                </div>
            </section>
        @elseif ($canShare)
            <div class="rd-callout rd-callout--info">
                <i class="ri-information-line" aria-hidden="true"></i>
                <p>Creating a link publishes this server publicly, so it needs an administrator whose access is not limited to a group or their own devices.</p>
            </div>
        @endif

        <div class="rd-card rd-card--flush">
            <div class="rd-card__header">
                <h2 class="rd-card__title">Links</h2>
                <span class="rd-muted">{{ number_format($links->total()) }} {{ Str::plural('link', $links->total()) }}</span>
            </div>
            <div class="rd-table-wrap" role="region" aria-label="Install links" tabindex="0">
                <table class="rd-table">
                    <thead>
                        <tr>
                            <th>Label</th>
                            <th>Created by</th>
                            <th>Created</th>
                            <th>Expires</th>
                            <th>Views</th>
                            <th>State</th>
                            <th class="rd-table__actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse ($links as $link)
                        <tr>
                            <td><span class="rd-table__primary">{{ $link->label ?: '—' }}</span></td>
                            <td class="rd-muted">{{ $link->creator?->username ?? '—' }}</td>
                            <td class="rd-muted">{{ $link->created_at?->format('Y-m-d H:i') ?? '—' }}</td>
                            <td class="rd-muted">{{ $link->expires_at->format('Y-m-d H:i') }}</td>
                            <td class="rd-muted">
                                {{ $link->views }}@if ($link->max_views !== null) / {{ $link->max_views }}@endif
                                @if ($link->last_viewed_at)
                                    <span class="rd-help">last {{ $link->last_viewed_at->diffForHumans() }}</span>
                                @endif
                            </td>
                            <td>
                                @php($state = ! $enabled && $link->state() === 'active' ? 'paused' : $link->state())
                                <span class="rd-badge rd-badge--{{ $state === 'active' ? 'online' : 'muted' }}">{{ ucfirst($state) }}</span>
                            </td>
                            <td class="rd-table__actions">
                                @if ($canManage && ! $link->isRevoked())
                                    <div class="rd-actions rd-actions--end">
                                        <form method="POST" action="{{ route('admin.install-shares.revoke', $link) }}" class="m-0">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="rd-btn rd-btn--danger" data-confirm="Revoke this install link? It will answer 404 immediately."><i class="ri-link-unlink-m" aria-hidden="true"></i> Revoke</button>
                                        </form>
                                    </div>
                                @elseif (! $canManage)
                                    <span class="rd-muted">View only</span>
                                @else
                                    <span class="rd-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                <div class="rd-empty">
                                    <i class="rd-empty__icon ri-link" aria-hidden="true"></i>
                                    <p class="rd-empty__title">No install links yet</p>
                                    <p class="rd-empty__body">Create one to send these install steps to someone outside this console.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @include('admin.partials.pagination', ['paginator' => $links])
        </div>
    </div>
@endsection
