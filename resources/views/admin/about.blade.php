@extends('layouts.admin')

@section('title', 'About')

@php
    // Passed by App\Http\Controllers\Admin\AboutController; defaults keep the view renderable.
    $application = $application ?? [];
    $build = $build ?? [];
    $schema = $schema ?? ['reachable' => false, 'driver' => '', 'version' => '', 'applied' => 0, 'pending' => 0, 'last_migration' => null, 'error' => null];
    $commit = $commit ?? null;
    $schemaTone = ! $schema['reachable'] ? 'offline' : ($schema['pending'] > 0 ? 'warning' : 'online');
    $schemaLabel = ! $schema['reachable'] ? 'Unreachable' : ($schema['pending'] > 0 ? $schema['pending'].' pending' : 'Up to date');
@endphp

@section('content')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.about'])
                <p class="rd-page-header__eyebrow">System</p>
                <h1 class="rd-page-header__title">About this server</h1>
                <p class="rd-page-header__description">
                    Versions, build shape, database and migration state. Copy this into a support
                    request instead of typing the versions out; it contains no credentials.
                </p>
            </div>
            <div class="rd-page-header__actions">
                <a href="{{ route('admin.support') }}" class="rd-btn rd-btn--ghost">
                    <i class="ri-bug-line" aria-hidden="true"></i> Support report
                </a>
            </div>
        </header>

        <div class="rd-form-grid rd-form-grid--2 rd-align-start">
            <section class="rd-card" aria-labelledby="about-application-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Runtime</p>
                        <h2 class="rd-card__title" id="about-application-title">Application</h2>
                    </div>
                    @if ($commit)
                        <span class="rd-badge rd-badge--muted rd-mono" title="Commit this checkout was built from">{{ $commit }}</span>
                    @endif
                </div>
                <div class="rd-card__body">
                    <dl class="rd-deflist">
                        @foreach ($application as $label => $value)
                            <div class="rd-deflist__row">
                                <dt>{{ $label }}</dt>
                                <dd class="rd-mono rd-break">{{ $value !== '' ? $value : '—' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </section>

            <section class="rd-card" aria-labelledby="about-build-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Configuration</p>
                        <h2 class="rd-card__title" id="about-build-title">Build</h2>
                    </div>
                </div>
                <div class="rd-card__body">
                    <dl class="rd-deflist">
                        @foreach ($build as $label => $value)
                            <div class="rd-deflist__row">
                                <dt>{{ $label }}</dt>
                                <dd class="rd-break {{ $value !== '' ? '' : 'rd-muted' }}">{{ $value !== '' ? $value : '—' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            </section>
        </div>

        <section class="rd-card" aria-labelledby="about-schema-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Database</p>
                    <h2 class="rd-card__title" id="about-schema-title">Schema</h2>
                    <p class="rd-help">
                        Migration state is read, never changed: run <code>php artisan migrate</code>
                        yourself, then reload this page.
                    </p>
                </div>
                <span class="rd-badge rd-badge--{{ $schemaTone }}">
                    <span class="dot" aria-hidden="true"></span>{{ $schemaLabel }}
                </span>
            </div>
            <div class="rd-card__body">
                @if (! $schema['reachable'])
                    <div class="rd-callout rd-callout--danger" role="status">
                        <i class="ri-database-2-line" aria-hidden="true"></i>
                        <div>
                            <strong>The database could not be reached.</strong>
                            <p class="rd-break">{{ $schema['error'] ?: 'No connection.' }}</p>
                        </div>
                    </div>
                @else
                    <div class="rd-form-grid rd-form-grid--3">
                        <div class="rd-field">
                            <span class="rd-label">Database</span>
                            <p class="rd-mono rd-break">{{ $schema['version'] ?: $schema['driver'] }}</p>
                            <span class="rd-help">Driver: {{ $schema['driver'] }}</span>
                        </div>
                        <div class="rd-field">
                            <span class="rd-label">Migrations applied</span>
                            <p class="rd-mono">{{ number_format($schema['applied']) }}</p>
                        </div>
                        <div class="rd-field">
                            <span class="rd-label">Pending migrations</span>
                            <p class="rd-mono">{{ number_format($schema['pending']) }}</p>
                            @if ($schema['pending'] > 0)
                                <span class="rd-help">Run <code>php artisan migrate</code> before using this version.</span>
                            @endif
                        </div>
                    </div>

                    <div class="rd-field">
                        <span class="rd-label">Last migration</span>
                        @if ($schema['last_migration'])
                            <p class="rd-mono rd-break">
                                {{ $schema['last_migration']['name'] }}
                                <span class="rd-muted">· batch {{ $schema['last_migration']['batch'] }}</span>
                            </p>
                        @else
                            <p class="rd-muted">No migration has been applied yet.</p>
                        @endif
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
