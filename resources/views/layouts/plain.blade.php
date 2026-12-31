<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark light">
    @hasSection('robots')
        @yield('robots')
    @endif
    <title>@yield('title', 'Install RustDesk') &middot; RD-API-Server</title>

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
{{--
    The standalone shell for pages that are not the admin console: the signed-in install page
    (`/me/install`) and a public install link (`/s/<token>`). It reuses the sign-in layout's
    centred canvas, theme bootstrap and local assets, but has no navigation — there is nothing
    here to navigate except the guide itself.
--}}
<body class="rd-auth">
<button type="button" class="rd-auth__theme rd-icon-btn" data-theme-toggle aria-label="Switch color theme" title="Switch color theme">
    <i class="ri-sun-line" aria-hidden="true"></i>
</button>

<main class="rd-stack rd-stack--lg rd-w-full rd-max-w-lg" id="main-content" tabindex="-1">
    <header class="rd-row rd-justify-between rd-align-start">
        <div class="rd-auth__brand">
            <span class="rd-logo rd-auth__mark"><i class="ri-remote-control-line" aria-hidden="true"></i></span>
            <span>RD-API-Server</span>
        </div>
        @yield('header-actions')
    </header>

    @if ($errors->any())
        <div class="rd-callout rd-callout--danger" role="alert">
            <i class="ri-error-warning-line" aria-hidden="true"></i><span>{{ $errors->first() }}</span>
        </div>
    @endif

    @yield('content')

    <footer class="rd-auth__footer">
        Self-hosted API and admin console for compatible RustDesk clients.<br>
        Independent open-source project — not affiliated with or endorsed by RustDesk.
    </footer>
</main>

<script src="{{ asset('assets/vendor/jquery/jquery.min.js') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/jquery/jquery.min.js')), 0, 12) }}"></script>
<script src="{{ asset('assets/js/app.js') }}?v={{ substr(hash_file('sha256', public_path('assets/js/app.js')), 0, 12) }}"></script>
@stack('scripts')
</body>
</html>
