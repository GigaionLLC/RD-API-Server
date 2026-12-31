<!DOCTYPE html>
<html lang="en" data-theme="dark" data-bs-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark light">
    <title>Confirm your identity · RD-API-Server</title>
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
    <section class="rd-auth__intro" aria-label="Why this step exists">
        <div class="rd-auth__brand">
            <span class="rd-logo rd-auth__mark"><i class="ri-remote-control-line" aria-hidden="true"></i></span>
            <span>RD-API-Server</span>
        </div>

        <div class="rd-stack rd-stack--md">
            <span class="rd-page-header__eyebrow">Sensitive change</span>
            <p class="rd-page-header__title">This change can hand out credentials, move access, or remove an account.</p>
            <p class="rd-page-header__description">A signed-in session alone is not enough for that. Prove one factor again and you will go straight back to where you were.</p>
        </div>

        <p class="rd-muted">The confirmation lasts {{ $window }} and applies to further sensitive changes in this session.<br>Independent open-source project — not affiliated with or endorsed by RustDesk.</p>
    </section>

    <section class="rd-auth__panel" aria-labelledby="confirm-title">
        <div class="rd-stack rd-stack--lg">
            <div class="rd-auth__brand">
                <span class="rd-logo rd-auth__mark"><i class="ri-lock-line" aria-hidden="true"></i></span>
                <span>RD-API-Server</span>
            </div>

            <div>
                <h1 class="rd-page-title" id="confirm-title">Confirm it's you</h1>
                <p class="rd-muted">Use one of the methods below, then repeat the action you started.</p>
            </div>

            @if ($errors->any())
                <div class="rd-callout rd-callout--danger" role="alert">
                    <i class="ri-error-warning-line" aria-hidden="true"></i>
                    <div><strong>Confirmation failed.</strong> {{ $errors->first() }}</div>
                </div>
            @endif

            @if ($canUsePassword)
                <form method="POST" action="{{ route('admin.confirm.store') }}" class="rd-stack rd-stack--md">
                    @csrf
                    <input type="hidden" name="method" value="password">
                    <div class="rd-field">
                        <label class="rd-label" for="confirm-password">Your password</label>
                        <input class="rd-input" id="confirm-password" name="password" type="password"
                               autocomplete="current-password" maxlength="255" required
                               @error('password') aria-invalid="true" aria-describedby="confirm-password-error" @enderror>
                        @error('password')<span class="rd-help rd-help--error" id="confirm-password-error">{{ $message }}</span>@enderror
                    </div>
                    <button type="submit" class="rd-btn rd-btn--primary rd-btn--block">
                        <i class="ri-check-line" aria-hidden="true"></i> Confirm with password
                    </button>
                </form>
            @endif

            @if ($hasTotp)
                @if ($canUsePassword)
                    <div class="rd-auth__divider">or</div>
                @endif
                <form method="POST" action="{{ route('admin.confirm.store') }}" class="rd-stack rd-stack--md">
                    @csrf
                    <input type="hidden" name="method" value="totp">
                    <div class="rd-field">
                        <label class="rd-label" for="confirm-code">Authenticator or recovery code</label>
                        <input class="rd-input" id="confirm-code" name="code" inputmode="numeric"
                               autocomplete="one-time-code" maxlength="32" required
                               @error('code') aria-invalid="true" aria-describedby="confirm-code-error" @enderror>
                        @error('code')<span class="rd-help rd-help--error" id="confirm-code-error">{{ $message }}</span>@enderror
                    </div>
                    <button type="submit" class="rd-btn rd-btn--primary rd-btn--block">
                        <i class="ri-shield-keyhole-line" aria-hidden="true"></i> Confirm with a code
                    </button>
                </form>
            @endif

            @if (count($passkeys) > 0)
                @if ($canUsePassword || $hasTotp)
                    <div class="rd-auth__divider">or</div>
                @endif
                <div class="rd-stack rd-stack--sm">
                    <button type="button" class="rd-btn rd-btn--ghost rd-btn--block" id="confirmPasskey">
                        <i class="ri-fingerprint-line" aria-hidden="true"></i> Confirm with a passkey
                    </button>
                    <span class="rd-help rd-help--error" id="confirmPasskeyError" role="alert" hidden></span>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.2fa.reauthenticate') }}">
                @csrf
                <button type="submit" class="rd-btn rd-btn--ghost rd-btn--block">
                    <i class="ri-login-box-line" aria-hidden="true"></i> Sign out and sign in again
                </button>
            </form>

            <footer class="rd-auth__footer">
                Nothing was changed yet. Your confirmation expires on its own.
            </footer>
        </div>
    </section>
</main>
<script src="{{ asset('assets/vendor/jquery/jquery.min.js') }}?v={{ substr(hash_file('sha256', public_path('assets/vendor/jquery/jquery.min.js')), 0, 12) }}"></script>
<script src="{{ asset('assets/js/app.js') }}?v={{ substr(hash_file('sha256', public_path('assets/js/app.js')), 0, 12) }}"></script>
@if (count($passkeys) > 0)
<script>
    $(function () {
        var $button = $('#confirmPasskey');
        var $error = $('#confirmPasskeyError');

        if (!RD.webauthn.supported()) {
            $button.prop('disabled', true);
            $error.prop('hidden', false).text('This browser cannot use passkeys. Use another method above.');
            return;
        }

        $button.on('click', function () {
            $button.prop('disabled', true);
            $error.prop('hidden', true).text('');

            RD.webauthnCeremony({
                optionsUrl: '{{ route('admin.confirm.passkey.options') }}',
                verifyUrl: '{{ route('admin.confirm.passkey') }}',
                create: false
            }).done(function (response) {
                window.location.assign(
                    response && response.redirect ? response.redirect : '{{ route('admin.dashboard') }}'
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
