<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark light">
    <title>@yield('title', 'My account') &middot; RD-API-Server</title>

    <script>
        (function () {
            try {
                var saved = window.localStorage.getItem('rd_theme');
                var theme = saved === 'light' || saved === 'dark'
                    ? saved
                    : 'dark';
                document.documentElement.setAttribute('data-theme', theme);
                document.documentElement.setAttribute('data-bs-theme', theme);
            } catch (error) {
                document.documentElement.setAttribute('data-theme', 'dark');
                document.documentElement.setAttribute('data-bs-theme', 'dark');
            }
        }());
    </script>

    <link href="{{ asset('assets/vendor/bootstrap/bootstrap.min.css') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/bootstrap/bootstrap.min.css')), 0, 12) }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/remixicon/remixicon.css') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/remixicon/remixicon.css')), 0, 12) }}" rel="stylesheet">
    <link href="{{ asset('assets/css/theme-dark.css') }}?v={{ substr(hash_file('sha256', public_path('assets/css/theme-dark.css')), 0, 12) }}" rel="stylesheet">
    @stack('styles')
</head>
<body>
<a class="rd-skip-link" href="#main-content">Skip to main content</a>

{{-- Same application shell as the console: the self-service area is the same product with a
     smaller navigation set, so it reuses the sidebar, navbar, theme and off-canvas behaviour
     from the shared stylesheet and script rather than growing a second shell. --}}
<div class="rd-app">
    @include('me.partials.sidebar')
    <button class="rd-sidebar__backdrop" type="button" aria-label="Close navigation" tabindex="-1"></button>

    <div class="rd-main">
        @include('me.partials.navbar')

        <main class="rd-content" id="main-content" tabindex="-1">
            @yield('content')
        </main>
    </div>
</div>

<script src="{{ asset('assets/vendor/jquery/jquery.min.js') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/jquery/jquery.min.js')), 0, 12) }}"></script>
<script src="{{ asset('assets/vendor/bootstrap/bootstrap.bundle.min.js') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/bootstrap/bootstrap.bundle.min.js')), 0, 12) }}"></script>
<script src="{{ asset('assets/js/app.js') }}?v={{ substr(hash_file('sha256', public_path('assets/js/app.js')), 0, 12) }}"></script>
@stack('scripts')
</body>
</html>
