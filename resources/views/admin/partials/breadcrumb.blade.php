{{--
    Page breadcrumb, derived from the sidebar definition (`App\Support\AdminMenu`) so the page and
    the menu can never name the same place differently. Renders nothing when the route is not on
    the menu, which keeps pages reached only from another page free to say what they like.

    Used as: @include('admin.partials.breadcrumb', ['route' => 'admin.strategies.index', 'leaf' => $strategy->name])
--}}
@php
    $trailText = \App\Support\AdminMenu::trail($route, $leaf ?? null);
@endphp
@if ($trailText !== '')
    <div class="rd-breadcrumb" aria-label="Breadcrumb">{{ $trailText }}</div>
@endif
