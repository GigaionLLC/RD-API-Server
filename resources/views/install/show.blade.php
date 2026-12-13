@extends('layouts.plain')
@section('title', 'Install RustDesk')

@section('header-actions')
    @if (auth()->user()?->is_admin || auth()->user()?->adminRoles->isNotEmpty())
        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.client-config.index') }}">
            <i class="ri-settings-5-line" aria-hidden="true"></i> Client config
        </a>
    @endif
@endsection

@section('content')
    <header class="rd-page-header rd-page-header--section">
        <div class="rd-page-header__copy">
            <p class="rd-page-header__eyebrow">Install</p>
            <h1 class="rd-page-header__title">Connect a device to this server</h1>
            <p class="rd-page-header__description">
                Download RustDesk, then point it at this deployment. The system below was guessed
                from your browser — pick another tab if it guessed wrong.
            </p>
        </div>
    </header>

    @include('install.partials.guide', ['guide' => $guide])
@endsection
