@extends('layouts.admin')
@section('title', 'Two-Factor Authentication')

@section('content')
    @include('admin.partials.flash')

    @include('partials.two_factor.panel')

    <div class="rd-card rd-card--quiet rd-max-w-lg" id="passkeyCard"
         data-options-url="{{ route('admin.passkeys.options') }}"
         data-store-url="{{ route('admin.passkeys.store') }}"
         data-passkey-update-template="{{ route('admin.passkeys.update', ['passkey' => '__ID__']) }}"
         data-passkey-delete-template="{{ route('admin.passkeys.destroy', ['passkey' => '__ID__']) }}">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-fingerprint-line" aria-hidden="true"></i> Passkeys (WebAuthn)</h2>
            <span class="rd-badge rd-badge--muted" data-passkey-count>{{ count($passkeys) }}</span>
        </div>
        <div class="rd-card__body rd-stack rd-stack--lg">
            <div class="rd-callout rd-callout--info">
                <i class="ri-information-line" aria-hidden="true"></i>
                <div>
                    A passkey signs you in without a password: your browser or security key keeps the
                    private half, and this server only ever stores the public half. It also works as a
                    second factor after your password. Sign-in needs HTTPS (or <span class="rd-mono">localhost</span>).
                </div>
            </div>

            @if (! $canRegisterPasskeys)
                <div class="rd-callout rd-callout--warning" role="status">
                    <i class="ri-lock-line" aria-hidden="true"></i>
                    <div>This account must sign in through your identity provider, so a passkey could not be used. Ask an administrator to allow local sign-in first.</div>
                </div>
            @endif

            <div data-passkey-unsupported hidden>
                <div class="rd-callout rd-callout--warning" role="status">
                    <i class="ri-error-warning-line" aria-hidden="true"></i>
                    <div>This browser cannot create or use passkeys. Use a current browser, or keep using an authenticator app.</div>
                </div>
            </div>

            <div class="rd-stack rd-stack--sm" data-passkey-list @if (count($passkeys) === 0) hidden @endif>
                @foreach ($passkeys as $passkey)
                    <div class="rd-card rd-card--quiet" data-passkey-row data-passkey-id="{{ $passkey->id }}">
                        <div class="rd-card__body rd-stack rd-stack--sm">
                            <form class="rd-actions rd-actions--wrap" data-passkey-rename>
                                <label class="rd-sr-only" for="passkey-name-{{ $passkey->id }}">Passkey name</label>
                                <input class="rd-input rd-grow" id="passkey-name-{{ $passkey->id }}" name="name"
                                       value="{{ $passkey->name }}" maxlength="{{ \App\Models\WebAuthnCredential::NAME_MAX_LENGTH }}" required>
                                <button type="submit" class="rd-btn rd-btn--ghost">
                                    <i class="ri-check-line" aria-hidden="true"></i> Rename
                                </button>
                                <button type="button" class="rd-btn rd-btn--danger" data-passkey-remove>
                                    <i class="ri-delete-bin-line" aria-hidden="true"></i> Remove
                                </button>
                            </form>
                            <span class="rd-help">
                                Added {{ $passkey->created_at?->format('Y-m-d') ?? 'unknown' }} ·
                                @if ($passkey->last_used_at)
                                    Last used {{ $passkey->last_used_at->diffForHumans() }}
                                @else
                                    Never used
                                @endif
                                @if ($passkey->transportList() !== [])
                                    · {{ implode(', ', $passkey->transportList()) }}
                                @endif
                            </span>
                        </div>
                    </div>
                @endforeach
            </div>

            <p class="rd-muted" data-passkey-empty @if (count($passkeys) > 0) hidden @endif>
                No passkey registered yet.
            </p>

            @if ($canRegisterPasskeys)
                @if ($recentlyAuthenticated)
                    @if (count($passkeys) >= $passkeyLimit)
                        <p class="rd-help">You have reached the limit of {{ $passkeyLimit }} passkeys. Remove one to add another.</p>
                    @else
                        <form class="rd-stack rd-stack--md" data-passkey-register>
                            <div class="rd-field">
                                <label class="rd-label" for="passkey-new-name">Name this passkey</label>
                                <input class="rd-input" id="passkey-new-name" name="name"
                                       maxlength="{{ \App\Models\WebAuthnCredential::NAME_MAX_LENGTH }}"
                                       placeholder="e.g. Laptop fingerprint" autocomplete="off"
                                       aria-describedby="passkey-new-name-help">
                                <span class="rd-help" id="passkey-new-name-help">Shown here so you can tell your passkeys apart. Your browser will ask for a fingerprint, face or PIN.</span>
                            </div>
                            <div class="rd-actions">
                                <button type="submit" class="rd-btn rd-btn--primary" data-passkey-add>
                                    <i class="ri-add-line" aria-hidden="true"></i> Add passkey
                                </button>
                            </div>
                        </form>
                    @endif
                @else
                    <p class="rd-help">Registering or removing a passkey needs a recent sign-in — use the sign-in prompt above.</p>
                @endif
            @endif
        </div>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        var $card = $('#passkeyCard');
        if (!$card.length) {
            return;
        }

        var updateTemplate = String($card.data('passkey-update-template') || '');
        var deleteTemplate = String($card.data('passkey-delete-template') || '');

        function passkeyUrl(template, id) {
            return template.replace('__ID__', encodeURIComponent(String(id)));
        }

        function follow(response) {
            if (response && typeof response.redirect === 'string' && response.redirect !== '') {
                window.location.assign(response.redirect);
                return;
            }

            window.location.reload();
        }

        function reportFailure(xhr, fallback) {
            if (RD.reauthRedirect(xhr)) {
                return;
            }

            var response = (xhr && xhr.responseJSON) || {};
            RD.toast(response.error || response.message || fallback, 'error');
        }

        if (!RD.webauthn.supported()) {
            $card.find('[data-passkey-unsupported]').prop('hidden', false);
            $card.find('[data-passkey-register]').remove();
        }

        $card.on('submit', '[data-passkey-register]', function (event) {
            event.preventDefault();
            var $form = $(this);
            var $button = $form.find('[data-passkey-add]');
            var name = String($form.find('input[name="name"]').val() || '').trim();

            $button.prop('disabled', true);
            RD.webauthnCeremony({
                optionsUrl: $card.data('options-url'),
                verifyUrl: $card.data('store-url'),
                create: true,
                verifyData: { name: name }
            }).done(function (response) {
                follow(response);
            }).fail(function (message) {
                RD.toast(String(message), 'error');
            }).always(function () {
                $button.prop('disabled', false);
            });
        });

        $card.on('submit', '[data-passkey-rename]', function (event) {
            event.preventDefault();
            var $form = $(this);
            var id = $form.closest('[data-passkey-row]').data('passkey-id');
            var name = String($form.find('input[name="name"]').val() || '').trim();

            RD.api({
                url: passkeyUrl(updateTemplate, id),
                method: 'PUT',
                json: true,
                data: { name: name }
            }).done(function (response) {
                follow(response);
            }).fail(function (xhr) {
                reportFailure(xhr, 'Could not rename this passkey');
            });
        });

        $card.on('click', '[data-passkey-remove]', function () {
            var trigger = this;
            var $row = $(trigger).closest('[data-passkey-row]');
            var id = $row.data('passkey-id');
            var name = String($row.find('input[name="name"]').val() || 'this passkey');

            RD.confirm(
                'Remove "' + name + '"? Signing in with it stops working immediately.',
                { title: 'Remove passkey', action: 'Remove', focusOrigin: trigger }
            ).then(function (confirmed) {
                if (!confirmed) {
                    return;
                }

                RD.api({
                    url: passkeyUrl(deleteTemplate, id),
                    method: 'DELETE',
                    json: true,
                    data: {}
                }).done(function (response) {
                    follow(response);
                }).fail(function (xhr) {
                    reportFailure(xhr, 'Could not remove this passkey');
                });
            });
        });
    });
</script>
@endpush
