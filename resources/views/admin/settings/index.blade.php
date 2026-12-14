@extends('layouts.admin')
@section('title', 'Settings')

@php
    $canEdit = auth()->user()->hasPermission('settings.edit');
    $smtpFields = [
        'smtp.host' => ['name' => 'host', 'label' => 'SMTP host', 'type' => 'text', 'placeholder' => 'smtp.example.com', 'help' => 'The mail server this console hands outgoing mail to.'],
        'smtp.port' => ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'placeholder' => '587', 'help' => 'Usually 587 with TLS, or 465 with SSL.'],
        'smtp.username' => ['name' => 'username', 'label' => 'Username', 'type' => 'text', 'placeholder' => '', 'help' => 'Leave empty if the server accepts mail without signing in.'],
        'smtp.from' => ['name' => 'from', 'label' => 'From address', 'type' => 'email', 'placeholder' => 'noreply@example.com', 'help' => 'The sender address on every mail this server sends.'],
    ];
@endphp

@section('content')
    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.settings.index'])
            <div class="rd-page-header__eyebrow">System</div>
            <h1 class="rd-page-header__title">Settings</h1>
            <p class="rd-page-header__description">How this server is configured. Values pinned by an environment variable are shown read-only; change those in the environment and restart.</p>
        </div>
    </header>

    @unless ($canEdit)
        <div class="rd-callout rd-callout--info"><i class="ri-eye-line" aria-hidden="true"></i><p>You have view-only access to settings.</p></div>
    @endunless

    <div class="rd-settings rd-stack rd-stack--lg" data-rd-settings data-can-edit="{{ $canEdit ? '1' : '0' }}">
        <div class="rd-subnav rd-settings__tabs" role="tablist" aria-label="Settings sections">
            @foreach ($tabs as $key => $tab)
                <button type="button" class="rd-subnav__link" role="tab" id="settings-tab-{{ $key }}"
                        aria-controls="settings-pane-{{ $key }}" data-settings-tab="{{ $key }}"
                        aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}">
                    <i class="{{ $tab['icon'] }}" aria-hidden="true"></i><span>{{ $tab['label'] }}</span>
                </button>
            @endforeach
        </div>

        @foreach ($tabs as $key => $tab)
            <section class="rd-settings__pane rd-stack rd-stack--lg" id="settings-pane-{{ $key }}" role="tabpanel"
                     aria-labelledby="settings-tab-{{ $key }}" data-settings-pane="{{ $key }}" @unless ($loop->first) hidden @endunless>
                <p class="rd-help">{{ $tab['intro'] }}</p>

                @if ($key === 'general')
                    <section class="rd-card rd-card--quiet" aria-labelledby="settings-connection-title">
                        <div class="rd-card__header">
                            <h2 class="rd-card__title" id="settings-connection-title">RustDesk connection</h2>
                        </div>
                        <div class="rd-card__body rd-stack rd-stack--sm">
                            <p class="rd-help">What every client is given. These come from the environment because the ID and relay servers must agree with them.</p>
                            @include('admin.settings._rows', ['rows' => $connection])
                        </div>
                    </section>

                    {{-- Dashboard announcement: Markdown, rendered with raw HTML stripped. --}}
                    <section class="rd-card rd-card--quiet" aria-labelledby="announcement-settings-title">
                        <div class="rd-card__header">
                            <h2 class="rd-card__title" id="announcement-settings-title">Dashboard announcement</h2>
                        </div>
                        <div class="rd-card__body">
                            <form class="rd-stack rd-stack--lg" data-rd-track data-url="{{ route('admin.settings.announcement') }}" data-method="PUT" novalidate>
                                <fieldset class="rd-fieldset-reset rd-stack rd-stack--lg" @disabled(! $canEdit)>
                                <p class="rd-help">Shown at the top of every administrator's dashboard. Leave it blank to hide the notice.</p>
                                <div class="rd-field">
                                    <label class="rd-label" for="announcement">Message</label>
                                    <textarea class="rd-input" id="announcement" name="announcement" rows="5"
                                              maxlength="{{ \App\Support\DashboardAnnouncement::MAX_LENGTH }}"
                                              aria-describedby="announcement-help"
                                              placeholder="Scheduled maintenance on Friday 20:00–22:00 UTC. Remote sessions will drop.">{{ $announcement['text'] }}</textarea>
                                    <span class="rd-help" id="announcement-help">
                                        Markdown is supported (**bold**, lists, links). Raw HTML is stripped and unsafe links are refused.
                                    </span>
                                </div>
                                <div class="rd-field">
                                    <label class="rd-label" for="announcement-level">Tone</label>
                                    <select class="rd-select" id="announcement-level" name="level">
                                        <option value="info" @selected($announcement['level'] === 'info')>Information</option>
                                        <option value="warning" @selected($announcement['level'] === 'warning')>Warning</option>
                                        <option value="critical" @selected($announcement['level'] === 'critical')>Critical</option>
                                    </select>
                                </div>
                                <div class="rd-actions">
                                    @if ($canEdit)
                                    <button type="submit" class="rd-btn rd-btn--primary rd-btn--save" data-state="idle">Save announcement</button>
                                    @endif
                                </div>
                                </fieldset>
                            </form>
                        </div>
                    </section>
                @endif

                @if ($key === 'email')
                    <section class="rd-card rd-card--quiet" aria-labelledby="smtp-settings-title">
                        <div class="rd-card__header">
                            <h2 class="rd-card__title" id="smtp-settings-title">SMTP server</h2>
                        </div>
                        <div class="rd-card__body">
                            <form class="rd-stack rd-stack--lg" id="smtpForm" data-rd-track data-url="{{ route('admin.settings.smtp') }}" data-method="PUT" novalidate>
                                <fieldset class="rd-fieldset-reset rd-stack rd-stack--lg" @disabled(! $canEdit)>
                                <p class="rd-help">Stored here and used for any field the environment leaves unset. Fields with an environment badge are fixed by the server's environment.</p>
                                <div class="rd-form-grid rd-form-grid--2">
                                    @foreach ($smtpFields as $settingKey => $field)
                                        @php $state = $smtp[$settingKey]; @endphp
                                        <div class="rd-field">
                                            <label class="rd-label" for="smtp-{{ $field['name'] }}">{{ $field['label'] }}</label>
                                            <input class="rd-input" id="smtp-{{ $field['name'] }}" name="{{ $field['name'] }}" type="{{ $field['type'] }}"
                                                   value="{{ $state['value'] }}" placeholder="{{ $field['placeholder'] }}" autocomplete="off"
                                                   aria-describedby="smtp-{{ $field['name'] }}-help"
                                                   @if ($field['type'] === 'number') min="1" max="65535" @endif
                                                   @if ($state['env']) readonly disabled @endif>
                                            <span class="rd-help" id="smtp-{{ $field['name'] }}-help">{{ $field['help'] }}</span>
                                            @if ($state['env'])
                                                @include('admin.settings._source', ['source' => ['kind' => 'env', 'var' => $state['env']]])
                                            @endif
                                        </div>
                                    @endforeach

                                    @php $passwordState = $smtp['smtp.password']; @endphp
                                    <div class="rd-field">
                                        <label class="rd-label" for="smtp-password">Password</label>
                                        @if ($passwordState['env'])
                                            <input class="rd-input" id="smtp-password" type="password" value="" placeholder="Set by the environment" readonly disabled aria-describedby="smtp-password-help">
                                            <span class="rd-help" id="smtp-password-help">Never shown.</span>
                                            @include('admin.settings._source', ['source' => ['kind' => 'env', 'var' => $passwordState['env']]])
                                        @else
                                            <input class="rd-input" id="smtp-password" name="password" type="password" autocomplete="new-password"
                                                   placeholder="{{ $smtpPasswordSaved ? '•••••••• (saved, not shown)' : '' }}" aria-describedby="smtp-password-help"
                                                   data-saved-placeholder="•••••••• (saved, not shown)">
                                            <span class="rd-help" id="smtp-password-help">Stored encrypted and never shown again. Leave blank to keep the saved one.</span>
                                            @if ($smtpPasswordSaved)
                                                <label class="rd-check">
                                                    <input type="checkbox" name="clear_password" value="1">
                                                    <span>Remove the saved password</span>
                                                </label>
                                            @endif
                                        @endif
                                    </div>

                                    @php $encryptionState = $smtp['smtp.encryption']; @endphp
                                    <div class="rd-field">
                                        <label class="rd-label" for="smtp-encryption">Encryption</label>
                                        <select class="rd-select" id="smtp-encryption" name="encryption" aria-describedby="smtp-encryption-help" @if ($encryptionState['env']) disabled @endif>
                                            <option value=""     @selected($encryptionState['value'] === '')>Automatic (use TLS when offered)</option>
                                            <option value="tls"  @selected($encryptionState['value'] === 'tls')>TLS (STARTTLS, required)</option>
                                            <option value="ssl"  @selected(in_array($encryptionState['value'], ['ssl', 'smtps'], true))>SSL (implicit TLS)</option>
                                            <option value="none" @selected($encryptionState['value'] === 'none')>None</option>
                                        </select>
                                        <span class="rd-help" id="smtp-encryption-help">How the connection to the SMTP server is protected.</span>
                                        @if ($encryptionState['env'])
                                            @include('admin.settings._source', ['source' => ['kind' => 'env', 'var' => $encryptionState['env']]])
                                        @endif
                                    </div>
                                </div>
                                </fieldset>
                            </form>
                        </div>
                    </section>
                @endif

                @if ($key === 'advanced')
                    <section class="rd-card rd-card--quiet" aria-labelledby="system-settings-title">
                        <div class="rd-card__header">
                            <h2 class="rd-card__title" id="system-settings-title">Stored key/value pairs</h2>
                        </div>
                        <div class="rd-card__body">
                            <form class="rd-stack rd-stack--lg" id="settingsForm" data-rd-track="pairs" data-url="{{ route('admin.settings.update') }}" data-method="PUT"
                                  data-settings="{{ json_encode((object) $rawSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}">
                                <fieldset class="rd-fieldset-reset rd-stack rd-stack--lg" @disabled(! $canEdit)>
                                <div class="rd-callout rd-callout--warning"><i class="ri-alert-line" aria-hidden="true"></i><p>Only change these if a guide tells you to. A key here has no effect unless something reads it.</p></div>
                                <div class="rd-stack rd-stack--sm" id="settingRows" aria-label="Key/value pairs"></div>
                                <div class="rd-actions rd-actions--wrap">
                                    @if ($canEdit)
                                        <button type="button" class="rd-btn rd-btn--ghost" id="addSetting"><i class="ri-add-line" aria-hidden="true"></i> Add setting</button>
                                    @endif
                                </div>
                                <span class="rd-help">Removing a row and saving deletes that setting.</span>
                                </fieldset>
                            </form>
                        </div>
                    </section>
                @endif

                @if ($tab['rows'] !== [])
                    <section class="rd-card rd-card--quiet" aria-label="{{ $tab['label'] }} values from the environment">
                        <div class="rd-card__body">
                            @include('admin.settings._rows', ['rows' => $tab['rows']])
                        </div>
                    </section>
                @endif
            </section>
        @endforeach

        @if ($canEdit)
            <div class="rd-savebar" data-rd-savebar role="region" aria-label="Unsaved changes" hidden>
                <span class="rd-savebar__count" data-rd-savebar-count aria-live="polite"></span>
                <div class="rd-actions">
                    <button type="button" class="rd-btn rd-btn--ghost" data-rd-savebar-discard>Discard</button>
                    <button type="button" class="rd-btn rd-btn--primary" data-rd-savebar-save>Save</button>
                </div>
            </div>
        @endif
    </div>
@endsection
