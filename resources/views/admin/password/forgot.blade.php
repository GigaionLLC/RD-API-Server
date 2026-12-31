<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark light">
    <title>Forgot password · RD-API-Server</title>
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
    <section class="rd-auth__intro" aria-label="About password recovery">
        <div class="rd-auth__brand">
            <span class="rd-logo rd-auth__mark"><i class="ri-remote-control-line" aria-hidden="true"></i></span>
            <span>RD-API-Server</span>
        </div>

        <div class="rd-stack rd-stack--md">
            <span class="rd-page-header__eyebrow">Account recovery</span>
            <p class="rd-page-header__title">A one-time link, sent to the address on the account.</p>
            <p class="rd-page-header__description">The link works once, expires after thirty minutes, and signing in with the new password ends every other session.</p>
        </div>

        <p class="rd-muted">Accounts that sign in through LDAP or single sign-on change their password at that provider, not here.</p>
    </section>

    <section class="rd-auth__panel" aria-labelledby="forgot-title">
        <div class="rd-stack rd-stack--lg">
            <div class="rd-auth__brand">
                <span class="rd-logo rd-auth__mark"><i class="ri-key-2-line" aria-hidden="true"></i></span>
                <span>RD-API-Server</span>
            </div>

            <div>
                <h1 class="rd-page-title" id="forgot-title">Forgot your password?</h1>
                <p class="rd-muted">Enter the email address on your console account and we will send a reset link.</p>
            </div>

            @if (session('status'))
                <div class="rd-callout rd-callout--success" role="status">
                    <i class="ri-mail-check-line" aria-hidden="true"></i>
                    <div>{{ session('status') }}</div>
                </div>
            @endif

            @if ($errors->any())
                <div class="rd-callout rd-callout--danger" role="alert">
                    <i class="ri-error-warning-line" aria-hidden="true"></i>
                    <div><strong>That did not work.</strong> {{ $errors->first() }}</div>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.password.email') }}" class="rd-stack rd-stack--md">
                @csrf
                <div class="rd-field">
                    <label class="rd-label" for="email">Email address</label>
                    <input class="rd-input" id="email" name="email" type="email" autocomplete="username"
                           maxlength="255" required autofocus
                           @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                    @error('email')<span class="rd-help rd-help--error" id="email-error">{{ $message }}</span>@enderror
                </div>
                <button type="submit" class="rd-btn rd-btn--primary rd-btn--block">
                    <i class="ri-mail-send-line" aria-hidden="true"></i> Send reset link
                </button>
            </form>

            <a href="{{ route('admin.login') }}" class="rd-btn rd-btn--ghost rd-btn--block">
                <i class="ri-arrow-left-line" aria-hidden="true"></i> Back to sign in
            </a>

            <footer class="rd-auth__footer">
                The answer is the same whether or not an account matches the address.
            </footer>
        </div>
    </section>
</main>
</body>
</html>
