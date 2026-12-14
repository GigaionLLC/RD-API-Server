@extends('layouts.admin')
@section('title', 'New control role')

@section('content')
    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-page-header__eyebrow">People / Connection rules / Control roles</div>
            <h1 class="rd-page-header__title">Create a control role</h1>
            <p class="rd-page-header__description">Choose the in-session capabilities an allow rule should record.</p>
        </div>
        <div class="rd-page-header__actions">
            <a href="{{ route('admin.control-roles.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back</a>
        </div>
    </header>

    <div class="rd-card rd-card--quiet rd-max-w-lg">
        <div class="rd-card__body">
            <form method="POST" action="{{ route('admin.control-roles.store') }}" class="rd-stack rd-stack--lg">
                @csrf
                @include('admin.control_roles._form')
                <div class="rd-actions">
                    <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-save-line" aria-hidden="true"></i> Create control role</button>
                </div>
            </form>
        </div>
    </div>
@endsection
