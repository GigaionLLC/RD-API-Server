<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark light">
    <meta name="referrer" content="no-referrer">
    <title>Choose a new password · RD-API-Server</title>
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
</head>
<body class="rd-auth">
<button type="button" class="rd-auth__theme rd-icon-btn" data-theme-toggle aria-label="Switch color theme" title="Switch color theme">
    <i class="ri-sun-line" aria-hidden="true"></i>
</button>
<main class="rd-auth__shell">
    <section class="rd-auth__intro" aria-label="About this reset">
        <div class="rd-auth__brand">
            <span class="rd-logo rd-auth__mark"><i class="ri-remote-control-line" aria-hidden="true"></i></span>
            <span>RD-API-Server</span>
        </div>

        <div class="rd-stack rd-stack--md">
            <span class="rd-page-header__eyebrow">Account recovery</span>
            <p class="rd-page-header__title">A new password ends every other session.</p>
            <p class="rd-page-header__description">API keys and client tokens issued from the old password stop working, and other browsers have to sign in again.</p>
        </div>

        <p class="rd-muted">This link works once and expires {{ $ttl }} minutes after it was sent.</p>
    </section>

    <section class="rd-auth__panel" aria-labelledby="reset-title">
        <div class="rd-stack rd-stack--lg">
            <div class="rd-auth__brand">
                <span class="rd-logo rd-auth__mark"><i class="ri-lock-password-line" aria-hidden="true"></i></span>
                <span>RD-API-Server</span>
            </div>

            <div>
                <h1 class="rd-page-title" id="reset-title">Choose a new password</h1>
                <p class="rd-muted">At least {{ $minLength }} characters.</p>
            </div>

            @if ($errors->any())
                <div class="rd-callout rd-callout--danger" role="alert">
                    <i class="ri-error-warning-line" aria-hidden="true"></i>
                    <div><strong>That did not work.</strong> {{ $errors->first() }}</div>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.password.update') }}" class="rd-stack rd-stack--md">
                @csrf
                <input type="hidden" name="account" value="{{ $account }}">
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="rd-field">
                    <label class="rd-label" for="password">New password</label>
                    <input class="rd-input" id="password" name="password" type="password"
                           autocomplete="new-password" minlength="{{ $minLength }}" maxlength="{{ $maxLength }}" required autofocus
                           @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                    @error('password')<span class="rd-help rd-help--error" id="password-error">{{ $message }}</span>@enderror
                </div>
                <div class="rd-field">
                    <label class="rd-label" for="password-confirmation">Repeat the new password</label>
                    <input class="rd-input" id="password-confirmation" name="password_confirmation" type="password"
                           autocomplete="new-password" minlength="{{ $minLength }}" maxlength="{{ $maxLength }}" required>
                </div>
                <button type="submit" class="rd-btn rd-btn--primary rd-btn--block">
                    <i class="ri-check-line" aria-hidden="true"></i> Set new password
                </button>
            </form>

            <a href="{{ route('admin.login') }}" class="rd-btn rd-btn--ghost rd-btn--block">
                <i class="ri-arrow-left-line" aria-hidden="true"></i> Back to sign in
            </a>

            <footer class="rd-auth__footer">
                If you did not ask for this, close this page and tell an administrator.
            </footer>
        </div>
    </section>
</main>
</body>
</html>
