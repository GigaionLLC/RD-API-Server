@extends('layouts.admin')
@section('title', 'Edit connection rule')

@section('content')
    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-page-header__eyebrow">People / Connection rules</div>
            <h1 class="rd-page-header__title">{{ $rule->name }}</h1>
            <p class="rd-page-header__description">{{ $canEdit ? 'Change who may reach which device.' : 'Review this rule. Your role can read connection rules but not change them.' }}</p>
        </div>
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.access-rules.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back</a>
        </div>
    </header>

    <div class="rd-card rd-card--quiet">
        <div class="rd-card__body">
            @unless ($canEdit)
                <div class="rd-callout rd-callout--info"><i class="ri-eye-line" aria-hidden="true"></i><p>You have view-only access to connection rules.</p></div>
            @endunless

            <form method="POST" action="{{ route('admin.access-rules.update', $rule) }}" class="rd-stack rd-stack--lg">
                @csrf
                @method('PUT')
                @include('admin.access_rules._form')
                @if ($canEdit)
                    <div class="rd-actions">
                        <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-save-line" aria-hidden="true"></i> Save rule</button>
                    </div>
                @endif
            </form>
        </div>
    </div>
@endsection
