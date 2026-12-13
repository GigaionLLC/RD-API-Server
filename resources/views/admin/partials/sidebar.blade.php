@php
    $menuGroups = \App\Support\AdminMenu::visibleFor(auth()->user());
    // One aggregate query, and only for someone who can open the queue. A client that
    // registered and is waiting is invisible otherwise: nothing else in the console says so.
    $pendingDeviceCount = \App\Support\NavBadges::pendingDevices(auth()->user());
@endphp

<aside class="rd-sidebar" id="rdSidebar" aria-label="Primary navigation">
    <button class="rd-sidebar__close" type="button" aria-label="Close navigation"
            aria-controls="rdSidebar">
        <i class="ri-close-line" aria-hidden="true"></i>
    </button>
    <a class="rd-sidebar__brand" href="{{ route('admin.dashboard') }}">
        <span class="rd-logo" aria-hidden="true"><i class="ri-remote-control-line"></i></span>
        <span class="rd-sidebar__brand-copy">
            <span class="rd-sidebar__brand-name">RD-API-Server</span>
            <span class="rd-sidebar__brand-meta">Administration</span>
        </span>
    </a>

    <nav class="rd-nav" aria-label="Administration" data-nav>
        {{-- The sidebar outgrew the screen: eight groups and twenty-eight pages is more than anyone
             scans. The filter is client-side only — it hides rows that are already in the DOM by
             matching the label and the term the page used to be called, so someone following an
             older guide can type the old name and still land on the right page. --}}
        <div class="rd-nav__filter">
            <label class="rd-nav__filter-label" for="rdNavFilter">Find a page</label>
            <div class="rd-nav__filter-field">
                <i class="ri-search-line" aria-hidden="true"></i>
                <input class="rd-nav__filter-input" id="rdNavFilter" type="search"
                       data-nav-filter placeholder="Name or older term" autocomplete="off" spellcheck="false"
                       aria-describedby="rdNavFilterHelp">
            </div>
            <p class="rd-nav__filter-help" id="rdNavFilterHelp">Matches page names and the terms they replaced.</p>
        </div>

        <p class="rd-nav__empty" data-nav-empty role="status" hidden>No page matches that search.</p>

        @foreach ($menuGroups as $group)
            @php
                $itemsId = 'nav-'.$group['key'].'-items';
                $groupHint = $group['hint'] === null ? null : \App\Support\AdminMenu::HINT_PREFIX.$group['hint'];
                // Marks the branch the current page lives in; the shell script keeps that branch
                // open and uses this to tell a deliberate collapse apart from "never opened".
                $groupHasCurrent = false;
                foreach ($group['items'] as $menuItem) {
                    if (\App\Support\AdminMenu::matches($menuItem, request())) {
                        $groupHasCurrent = true;
                        break;
                    }
                }
            @endphp
            <section class="rd-nav__group{{ $groupHasCurrent ? ' is-current' : '' }}" data-nav-group="{{ $group['key'] }}">
                <button class="rd-nav__group-toggle" type="button" aria-expanded="true"
                        aria-controls="{{ $itemsId }}"
                        @if ($groupHint !== null) title="{{ $groupHint }}" @endif>
                    <span>{{ $group['label'] }}</span>
                    <i class="ri-arrow-down-s-line" aria-hidden="true"></i>
                </button>
                <div class="rd-nav__group-items" id="{{ $itemsId }}">
                    @foreach ($group['items'] as $menuItem)
                        @php
                            $isCurrent = \App\Support\AdminMenu::matches($menuItem, request());
                            $hint = $menuItem['hint'] === null ? null : \App\Support\AdminMenu::HINT_PREFIX.$menuItem['hint'];
                        @endphp
                        <a href="{{ route($menuItem['route']) }}"
                           class="rd-nav__item {{ $isCurrent ? 'active' : '' }}"
                           data-nav-item
                           @if ($isCurrent) aria-current="page" @endif
                           @if ($hint !== null) title="{{ $hint }}" @endif>
                            <i class="{{ $menuItem['icon'] }}" aria-hidden="true"></i>
                            <span class="rd-nav__item-label">{{ $menuItem['label'] }}</span>
                            @if ($menuItem['key'] === 'pending' && $pendingDeviceCount > 0)
                                <span class="rd-nav__count" title="{{ $pendingDeviceCount }} waiting for approval">{{ $pendingDeviceCount }}<span class="visually-hidden"> waiting for approval</span></span>
                            @endif
                            @if ($hint !== null)
                                <span class="rd-nav__item-hint">{{ $hint }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            </section>
        @endforeach
    </nav>

    {{-- The version is here rather than buried in a settings page because the first
         question on every support thread is "which version are you on", and an operator
         should be able to answer it from whatever screen they are already looking at. --}}
    <div class="rd-sidebar__footer">
        Self-hosted &middot; Independent
        <span class="rd-sidebar__version">v{{ config('app.version') }}</span>
    </div>
</aside>
