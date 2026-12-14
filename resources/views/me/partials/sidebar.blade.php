@php
    $menuItems = \App\Support\MeMenu::items();
@endphp

<aside class="rd-sidebar" id="rdSidebar" aria-label="My account navigation">
    <button class="rd-sidebar__close" type="button" aria-label="Close navigation"
            aria-controls="rdSidebar">
        <i class="ri-close-line" aria-hidden="true"></i>
    </button>
    <a class="rd-sidebar__brand" href="{{ route('me.index') }}">
        <span class="rd-logo" aria-hidden="true"><i class="ri-remote-control-line"></i></span>
        <span class="rd-sidebar__brand-copy">
            <span class="rd-sidebar__brand-name">RD-API-Server</span>
            <span class="rd-sidebar__brand-meta">My account</span>
        </span>
    </a>

    {{-- No group toggles and no filter: four or five destinations are readable at a glance, and
         every one of them is reachable by every signed-in account, so there is nothing to
         permission-filter or search. --}}
    <nav class="rd-nav" aria-label="My account">
        @foreach ($menuItems as $menuItem)
            @php $isCurrent = \App\Support\MeMenu::matches($menuItem, request()); @endphp
            <a href="{{ route($menuItem['route']) }}"
               class="rd-nav__item {{ $isCurrent ? 'active' : '' }}"
               @if ($isCurrent) aria-current="page" @endif>
                <i class="{{ $menuItem['icon'] }}" aria-hidden="true"></i>
                <span class="rd-nav__item-label">{{ $menuItem['label'] }}</span>
            </a>
        @endforeach
    </nav>

    <div class="rd-sidebar__footer">
        Self-hosted &middot; Independent
        <span class="rd-sidebar__version">v{{ config('app.version') }}</span>
    </div>
</aside>
