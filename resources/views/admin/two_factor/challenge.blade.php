<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark light">
    <title>Two-factor authentication · RD-API-Server</title>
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
@php($emailMethod = ($method ?? 'totp') === 'email')
<body class="rd-auth">
<button type="button" class="rd-auth__theme rd-icon-btn" data-theme-toggle aria-label="Switch color theme" title="Switch color theme">
    <i class="ri-sun-line" aria-hidden="true"></i>
</button>
<main class="rd-auth__shell">
    <section class="rd-auth__intro" aria-label="Security verification">
        <div class="rd-auth__brand">
            <span class="rd-logo rd-auth__mark"><i class="ri-remote-control-line" aria-hidden="true"></i></span>
            <span>RD-API-Server</span>
        </div>

        <div class="rd-stack rd-stack--md">
            <span class="rd-page-header__eyebrow">Account protection</span>
            <p class="rd-page-header__title">One more check keeps remote operations in trusted hands.</p>
            <p class="rd-page-header__description">{{ $emailMethod ? 'Enter the verification code we just emailed to the address on your account.' : 'Use your authenticator code or one of the recovery codes saved during enrollment.' }}</p>
        </div>

        <p class="rd-muted">This verification completes your admin-console sign-in.<br>Independent open-source project — not affiliated with or endorsed by RustDesk.</p>
    </section>

    <section class="rd-auth__panel" aria-labelledby="challenge-title">
        <div class="rd-stack rd-stack--lg">
            <div class="rd-auth__brand">
                <span class="rd-logo rd-auth__mark"><i class="ri-shield-keyhole-line" aria-hidden="true"></i></span>
                <span>RD-API-Server</span>
            </div>

            <div>
                <h1 class="rd-page-title" id="challenge-title">{{ $emailMethod ? 'Email verification' : 'Two-factor authentication' }}</h1>
                <p class="rd-muted">{{ $emailMethod ? 'Enter the six-digit code from the verification email. It expires in five minutes.' : 'Enter the six-digit code from your authenticator app, or a recovery code.' }}</p>
            </div>

            @if ($errors->any())
                <div class="rd-callout rd-callout--danger" role="alert">
                    <i class="ri-error-warning-line" aria-hidden="true"></i>
                    <div>
                        <strong>Verification failed.</strong> {{ $errors->first() }}
                        @if (! $emailMethod)
                            <p class="rd-help">Each recovery code works once. If you no longer have the authenticator, ask an administrator to reset two-factor authentication for this account.</p>
                        @endif
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.2fa.challenge.verify') }}" class="rd-stack rd-stack--md">
                @csrf
                <div class="rd-field">
                    <label class="rd-label" for="code">Authentication code</label>
                    <input class="rd-input" id="code" name="code" inputmode="numeric"
                           autocomplete="one-time-code" placeholder="000000" required autofocus
                           @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                    @error('code')<span class="rd-help rd-help--error" id="code-error">{{ $message }}</span>@enderror
                </div>
                <button type="submit" class="rd-btn rd-btn--primary rd-btn--block">
                    <i class="ri-login-box-line" aria-hidden="true"></i> Verify
                </button>
            </form>

            @if (($passkeyCount ?? 0) > 0)
                <div class="rd-auth__divider">or</div>
                <div class="rd-stack rd-stack--sm">
                    <button type="button" class="rd-btn rd-btn--ghost rd-btn--block" id="passkeyChallenge">
                        <i class="ri-fingerprint-line" aria-hidden="true"></i> Use a passkey instead
                    </button>
                    <span class="rd-help rd-help--error" id="passkeyChallengeError" role="alert" hidden></span>
                </div>
            @endif

            <a href="{{ route('admin.login') }}" class="rd-btn rd-btn--ghost rd-btn--block">Cancel</a>

            <footer class="rd-auth__footer">{{ $emailMethod ? 'No email? Check your spam folder, then sign in again to receive a new code.' : 'If you no longer have access to your authenticator, use an unused recovery code.' }}</footer>
        </div>
    </section>
</main>
<script src="{{ asset('assets/vendor/jquery/jquery.min.js') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/jquery/jquery.min.js')), 0, 12) }}"></script>
<script src="{{ asset('assets/js/app.js') }}?v={{ substr(hash_file('sha256', public_path('assets/js/app.js')), 0, 12) }}"></script>
@if (($passkeyCount ?? 0) > 0)
<script>
    $(function () {
        var $button = $('#passkeyChallenge');
        var $error = $('#passkeyChallengeError');

        if (!RD.webauthn.supported()) {
            $button.closest('.rd-stack').remove();
            $('.rd-auth__divider').last().remove();
            return;
        }

        $button.on('click', function () {
            $button.prop('disabled', true);
            $error.prop('hidden', true).text('');

            RD.webauthnCeremony({
                optionsUrl: '{{ route('admin.2fa.challenge.passkey.options') }}',
                verifyUrl: '{{ route('admin.2fa.challenge.passkey') }}',
                create: false
            }).done(function (response) {
                window.location.assign(
                    response && response.redirect ? response.redirect : '{{ route('admin.login') }}'
                );
            }).fail(function (message) {
                $error.prop('hidden', false).text(String(message));
            }).always(function () {
                $button.prop('disabled', false);
            });
        });
    });
</script>
@endif
</body>
</html>
