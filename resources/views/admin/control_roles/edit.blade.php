@extends('layouts.admin')
@section('title', 'Edit control role')

@section('content')
    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-page-header__eyebrow">People / Connection rules / Control roles</div>
            <h1 class="rd-page-header__title">{{ $role->name }}</h1>
            <p class="rd-page-header__description">{{ $canEdit ? 'Change the capabilities this role records.' : 'Review this control role. Your role can read it but not change it.' }}</p>
        </div>
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.control-roles.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back</a>
        </div>
    </header>

    <div class="rd-card rd-card--quiet rd-max-w-lg">
        <div class="rd-card__body rd-stack rd-stack--lg">
            @unless ($canEdit)
                <div class="rd-callout rd-callout--info"><i class="ri-eye-line" aria-hidden="true"></i><p>You have view-only access to control roles.</p></div>
            @endunless
            @if ($usedBy > 0)
                <div class="rd-callout rd-callout--info">
                    <i class="ri-link" aria-hidden="true"></i>
                    <p>Used by {{ $usedBy }} {{ \Illuminate\Support\Str::plural('rule', $usedBy) }}.</p>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.control-roles.update', $role) }}" class="rd-stack rd-stack--lg">
                @csrf
                @method('PUT')
                @include('admin.control_roles._form')
                @if ($canEdit)
                    <div class="rd-actions">
                        <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-save-line" aria-hidden="true"></i> Save control role</button>
                    </div>
                @endif
            </form>
        </div>
    </div>
@endsection
