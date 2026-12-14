{{--
    The install guide itself, shared by the signed-in page (`/me/install`) and a public install
    link (`/s/<token>`), so the two can never disagree about what to do.

    Everything here comes from `App\Services\InstallGuideService`: this server's four connection
    values, the official download link, the client's own menu path, and the per-OS command built
    by `ClientConfigService`. Nothing in this partial belongs to the console — no user, device,
    policy or audit data — because a share link shows it to someone with no account here.

    The OS switcher is `.rd-subnav`, the design system's "sibling views of one screen" component:
    a tab is a link with `?os=`, so the page is server-rendered, works without JavaScript, and
    keeps the current URL (a share token included) intact.

    Expects: $guide (array from InstallGuideService::guide()).
--}}
@php
    $selected = $guide['selected'];
    $command = $guide['commands'][$selected] ?? null;
@endphp

<div class="rd-stack rd-stack--lg">
    <nav class="rd-subnav" aria-label="Choose the operating system">
        @foreach ($guide['systems'] as $system)
            <a class="rd-subnav__link"
               href="{{ request()->fullUrlWithQuery(['os' => $system['key']]) }}"
               @if ($system['selected']) aria-current="page" @endif>
                <i class="{{ ['windows' => 'ri-windows-fill', 'macos' => 'ri-apple-fill', 'linux' => 'ri-ubuntu-fill', 'android' => 'ri-android-fill', 'ios' => 'ri-smartphone-line'][$system['key']] ?? 'ri-computer-line' }}" aria-hidden="true"></i>
                {{ $system['label'] }}
            </a>
        @endforeach
    </nav>

    @unless ($guide['configured'])
        <div class="rd-callout rd-callout--warning" role="status">
            <i class="ri-error-warning-line" aria-hidden="true"></i>
            <div>
                <strong>This server has not published its connection details yet.</strong>
                {{ implode(' and ', $guide['missing']) }} {{ count($guide['missing']) === 1 ? 'is' : 'are' }} missing,
                so a client cannot be pointed here until an administrator sets them.
            </div>
        </div>
    @endunless

    <section class="rd-card" aria-labelledby="install-step-one">
        <div class="rd-card__header">
            <div>
                <p class="rd-card__eyebrow">Step 1</p>
                <h2 class="rd-card__title" id="install-step-one">Install the RustDesk client</h2>
            </div>
            <span class="rd-badge rd-badge--info">{{ $guide['download']['version'] }}</span>
        </div>
        <div class="rd-card__body rd-stack rd-stack--sm">
            <p>
                Download the official {{ $guide['selected_label'] }} build of RustDesk
                <strong>{{ $guide['download']['version'] }}</strong> — the version this server is
                verified against — from the RustDesk project's release page.
            </p>
            <div class="rd-actions rd-actions--wrap">
                <a class="rd-btn rd-btn--primary" href="{{ $guide['download']['url'] }}" rel="noopener noreferrer" target="_blank">
                    <i class="ri-download-2-line" aria-hidden="true"></i> Download RustDesk {{ $guide['download']['version'] }}
                </a>
                <a class="rd-btn rd-btn--ghost" href="{{ $guide['download']['releases_url'] }}" rel="noopener noreferrer" target="_blank">
                    All releases
                </a>
            </div>
            <p class="rd-help">
                The download comes from the RustDesk project, not from this server: this server
                never hosts or mirrors an installer. Run the installer and open the app before
                continuing.
            </p>
        </div>
    </section>

    <section class="rd-card" aria-labelledby="install-step-two">
        <div class="rd-card__header">
            <div>
                <p class="rd-card__eyebrow">Step 2</p>
                <h2 class="rd-card__title" id="install-step-two">Point it at this server</h2>
            </div>
        </div>
        <div class="rd-card__body rd-stack rd-stack--md">
            @if ($guide['selected_mobile'])
                <ol class="rd-stack rd-stack--sm">
                    <li>Open RustDesk and go to the <strong>Settings</strong> tab.</li>
                    <li>Tap the <strong>QR scanner</strong> icon in the top right of the Settings screen.</li>
                    <li>Scan the code below, then confirm the values it fills in.</li>
                </ol>

                @if ($guide['qr_svg'] !== null)
                    <div class="rd-stack rd-stack--sm">
                        <div class="rd-config-qr__frame">{!! $guide['qr_svg'] !!}</div>
                        <p class="rd-help">Scanning fills in the ID server, relay server, public key and API server at once.</p>
                    </div>
                @endif

                <p class="rd-help">
                    No scanner? Open {{ $guide['menu_path'] }} and type the four values listed
                    further down this page.
                </p>
            @else
                <ol class="rd-stack rd-stack--sm">
                    <li>Copy the configuration string below.</li>
                    <li>In RustDesk, open <strong>{{ $guide['menu_path'] }}</strong>.</li>
                    <li>Use the paste button (<em>Import server config</em>) next to those fields, then confirm.</li>
                </ol>

                @if ($guide['config_string'] !== '')
                    <div class="rd-config-output">
                        <div class="rd-config-output__header">
                            <label class="rd-label" for="installConfigString">Configuration string</label>
                            <button type="button" class="rd-icon-btn rd-copy" data-copy="#installConfigString" aria-label="Copy the configuration string" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                        </div>
                        <textarea class="rd-code-output rd-mono" readonly id="installConfigString">{{ $guide['config_string'] }}</textarea>
                    </div>
                @endif

                @if ($command !== null)
                    <div class="rd-stack rd-stack--sm">
                        <p class="rd-help">
                            Already installed and prefer a terminal? This one line applies the same
                            configuration on {{ $command['label'] }} ({{ $command['shell'] }}).
                        </p>
                        <div class="rd-config-output">
                            <div class="rd-config-output__header">
                                <label class="rd-label" for="installCommand">Applied from a terminal</label>
                                <button type="button" class="rd-icon-btn rd-copy" data-copy="#installCommand" aria-label="Copy the {{ $command['label'] }} command" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                            </div>
                            <textarea class="rd-code-output rd-mono" readonly id="installCommand">{{ $command['command'] }}</textarea>
                        </div>
                    </div>
                @endif

                <p class="rd-help">
                    On a phone or tablet, switch to the Android or iOS tab above for the QR code.
                </p>
            @endif
        </div>
    </section>

    <section class="rd-card" aria-labelledby="install-values">
        <div class="rd-card__header">
            <div>
                <p class="rd-card__eyebrow">What you connected to</p>
                <h2 class="rd-card__title" id="install-values">The four connection values</h2>
            </div>
        </div>
        <div class="rd-card__body">
            <dl class="rd-stack rd-stack--md">
                @foreach ($guide['explanations'] as $entry)
                    <div class="rd-stack rd-stack--sm">
                        <dt class="rd-label rd-mb-0">{{ $entry['label'] }}</dt>
                        <dd class="rd-stack rd-stack--sm">
                            @if ($entry['value'] !== '')
                                <div class="rd-code-block">{{ $entry['value'] }}</div>
                            @else
                                <span class="rd-muted">not set on this server</span>
                            @endif
                            <p class="rd-help rd-mb-0">{{ $entry['explanation'] }}</p>
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>
</div>
