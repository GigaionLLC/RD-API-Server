{{--
    Client Config section switcher. Both pages of the screen render it, so "Generate" and
    "Available options" stay one step apart; `aria-current="page"` marks the active one.
--}}
@php
    $clientConfigPage = $clientConfigPage ?? 'generate';
@endphp
<nav class="rd-subnav" aria-label="Client Config pages">
    <a class="rd-subnav__link" href="{{ route('admin.client-config.index') }}" @if ($clientConfigPage === 'generate') aria-current="page" @endif>
        <i class="ri-magic-line" aria-hidden="true"></i><span>Generate</span>
    </a>
    <a class="rd-subnav__link" href="{{ route('admin.client-config.options') }}" @if ($clientConfigPage === 'options') aria-current="page" @endif>
        <i class="ri-list-check-2" aria-hidden="true"></i><span>Available options</span>
    </a>
</nav>
