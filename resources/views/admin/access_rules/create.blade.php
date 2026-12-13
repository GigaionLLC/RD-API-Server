@extends('layouts.admin')
@section('title', 'New connection rule')

@section('content')
    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-page-header__eyebrow">People / Connection rules</div>
            <h1 class="rd-page-header__title">Create a connection rule</h1>
            <p class="rd-page-header__description">Decide who may reach which device. The first matching rule by priority decides; the default action covers everything else.</p>
        </div>
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.access-rules.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back</a>
        </div>
    </header>

    <div class="rd-card rd-card--quiet">
        <div class="rd-card__body">
            <form method="POST" action="{{ route('admin.access-rules.store') }}" class="rd-stack rd-stack--lg">
                @csrf
                @include('admin.access_rules._form')
                <div class="rd-actions">
                    <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-save-line" aria-hidden="true"></i> Create rule</button>
                </div>
            </form>
        </div>
    </div>
@endsection
