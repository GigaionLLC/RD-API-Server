@extends('layouts.plain')
@section('title', 'Install RustDesk')

@section('robots')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    <header class="rd-page-header rd-page-header--section">
        <div class="rd-page-header__copy">
            <p class="rd-page-header__eyebrow">Shared install link</p>
            <h1 class="rd-page-header__title">Connect a device to this server</h1>
            <p class="rd-page-header__description">
                Someone who manages this server shared these install steps with you. Download
                RustDesk, then point it at this deployment.
            </p>
        </div>
        <div class="rd-page-header__actions">
            <span class="rd-badge rd-badge--muted">
                <i class="ri-time-line" aria-hidden="true"></i>
                Expires {{ $expiresAt->toFormattedDateString() }}
            </span>
            @if ($viewsLeft !== null)
                <span class="rd-badge rd-badge--muted">
                    {{ $viewsLeft }} {{ Str::plural('view', $viewsLeft) }} left
                </span>
            @endif
        </div>
    </header>

    @include('install.partials.guide', ['guide' => $guide])
@endsection
