{{--
    Client Config section switcher. Both pages of the screen render it, so the two deployment
    pages stay one step apart; `aria-current="page"` marks the active one. Labels come from the
    sidebar definition, so a tab and its menu entry can never disagree.
--}}
@php
    $clientConfigPage = $clientConfigPage ?? 'generate';
@endphp
<nav class="rd-subnav" aria-label="Deploy &amp; configure clients">
    <a class="rd-subnav__link" href="{{ route('admin.client-config.index') }}" @if ($clientConfigPage === 'generate') aria-current="page" @endif>
        <i class="ri-qr-code-line" aria-hidden="true"></i><span>{{ \App\Support\AdminMenu::labelFor('admin.client-config.index') }}</span>
    </a>
    <a class="rd-subnav__link" href="{{ route('admin.client-config.options') }}" @if ($clientConfigPage === 'options') aria-current="page" @endif>
        <i class="ri-list-check-2" aria-hidden="true"></i><span>{{ \App\Support\AdminMenu::labelFor('admin.client-config.options') }}</span>
    </a>
</nav>
