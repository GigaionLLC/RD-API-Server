@extends('layouts.admin')
@section('title', 'Install & connect')

@section('content')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.client-config.index'])
                <p class="rd-page-header__eyebrow">Deployment assistant</p>
                <h1 class="rd-page-header__title">Install &amp; connect</h1>
                <p class="rd-page-header__description">Everything a new machine needs to reach this server: the connection values, an install command or QR code per platform, and the file name to hand out. Nothing here changes the server's own settings.</p>
            </div>
            <div class="rd-page-header__actions">
                <a href="{{ route('me.install') }}" class="rd-btn rd-btn--ghost"><i class="ri-download-2-line" aria-hidden="true"></i> Installer page</a>
            </div>
        </header>

        @include('admin.client_config.subnav', ['clientConfigPage' => 'generate'])

        <div class="rd-callout rd-callout--warning" role="status">
            <i class="ri-smartphone-line" aria-hidden="true"></i>
            <p>
                <strong>Clients must be RustDesk {{ e($minClientVersion ?? \App\Support\ClientVersion::floor()) }} or newer.</strong>
                Older clients still connect, but they are not supported and the device list badges them,
                so install a current client. The floor is set by <code>RUSTDESK_MIN_CLIENT_VERSION</code>.
            </p>
        </div>

        <ol class="rd-config-steps" aria-label="Client configuration workflow">
            <li class="rd-config-steps__item {{ $configString ? 'is-complete' : 'is-current' }}"><div><strong>Configure</strong><small>Server endpoints and key</small></div></li>
            <li class="rd-config-steps__item {{ $configString ? 'is-complete' : '' }}"><div><strong>Generate</strong><small>Build client-ready outputs</small></div></li>
            <li class="rd-config-steps__item {{ $configString ? 'is-current' : '' }}"><div><strong>Distribute</strong><small>Copy, scan, or deploy</small></div></li>
        </ol>

        <section class="rd-card" aria-labelledby="client-config-generator-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Step 1</p>
                    <h2 class="rd-card__title" id="client-config-generator-title">Configure deployment</h2>
                </div>
            </div>
            <div class="rd-card__body rd-stack rd-stack--md">
                <div class="rd-callout rd-callout--info">
                    <i class="ri-information-line" aria-hidden="true"></i>
                    <p>Values are prefilled from this server's RustDesk configuration. Review them here without changing the stored server settings, then generate formats for mobile, desktop, command-line, or managed installation.</p>
                </div>

                <form method="POST" action="{{ route('admin.client-config.generate') }}" class="rd-stack rd-stack--md">
                    @csrf
                    <div class="rd-form-grid rd-form-grid--2">
                        <div class="rd-field">
                            <label class="rd-label" for="host">ID / Rendezvous server</label>
                            <input class="rd-input" id="host" name="host" value="{{ old('host', $host) }}" placeholder="rustdesk.example.com" required @error('host') aria-invalid="true" aria-describedby="host-error" @enderror>
                            <span class="rd-help">{{ \App\Support\RustDeskTerms::explanation('ID server') }}</span>
                            @error('host')<span class="rd-help rd-help--error" id="host-error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="key">Public key</label>
                            <input class="rd-input rd-mono" id="key" name="key" value="{{ old('key', $key) }}" placeholder="hbbs public key (…=)" @error('key') aria-invalid="true" aria-describedby="key-error" @enderror>
                            <span class="rd-help">{{ \App\Support\RustDeskTerms::explanation('Public key') }}</span>
                            @error('key')<span class="rd-help rd-help--error" id="key-error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="relay">Relay server</label>
                            <input class="rd-input" id="relay" name="relay" value="{{ old('relay', $relay) }}" placeholder="rustdesk.example.com (optional)" @error('relay') aria-invalid="true" aria-describedby="relay-error" @enderror>
                            <span class="rd-help">{{ \App\Support\RustDeskTerms::explanation('Relay server') }}</span>
                            @error('relay')<span class="rd-help rd-help--error" id="relay-error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="api">API server</label>
                            <input class="rd-input" id="api" name="api" value="{{ old('api', $api) }}" placeholder="https://api.example.com" @error('api') aria-invalid="true" aria-describedby="api-error" @enderror>
                            <span class="rd-help">{{ \App\Support\RustDeskTerms::explanation('API server') }}</span>
                            @error('api')<span class="rd-help rd-help--error" id="api-error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="unlock_pin">Default unlock PIN <span class="rd-muted">(optional)</span></label>
                            <input class="rd-input rd-mono" id="unlock_pin" name="unlock_pin" type="password" placeholder="e.g. 4821" minlength="4" maxlength="128" pattern="[A-Za-z0-9._~-]{4,128}" autocomplete="new-password" aria-describedby="unlock-pin-help" @error('unlock_pin') aria-invalid="true" aria-errormessage="unlock-pin-error" @enderror>
                            <span class="rd-help" id="unlock-pin-help">Protects local client settings. Use 4–128 letters, numbers, or <code>._~-</code>. The PIN is submitted securely and never placed in the page URL.</span>
                            @error('unlock_pin')<span class="rd-help rd-help--error" id="unlock-pin-error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="strategy">Install script from a device policy <span class="rd-muted">(optional)</span></label>
                            <select class="rd-select" id="strategy" name="strategy" @error('strategy') aria-invalid="true" aria-describedby="strategy-error" @enderror>
                                <option value="">— None —</option>
                                @foreach ($strategies as $strategy)
                                    <option value="{{ $strategy->id }}" @selected((int) old('strategy', $strategyId) === $strategy->id)>{{ $strategy->name }}</option>
                                @endforeach
                            </select>
                            <span class="rd-help">Turns the policy's options into <code>rustdesk --option …</code> commands, for a script that configures a client before it first starts. A strategy is what the server stores; a policy is what the device gets.</span>
                            @error('strategy')<span class="rd-help rd-help--error" id="strategy-error">{{ $message }}</span>@enderror
                        </div>
                    </div>
                    <div class="rd-actions rd-actions--end">
                        <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-magic-line" aria-hidden="true"></i> Generate client config</button>
                    </div>
                </form>
            </div>
        </section>

        @if ($scriptWarning)
            <div class="rd-callout rd-callout--danger" role="alert">
                <i class="ri-error-warning-line" aria-hidden="true"></i>
                <p>{{ $scriptWarning }}</p>
            </div>
        @endif

        @if ($installScript)
            <section class="rd-card" aria-labelledby="install-script-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Managed deployment</p>
                        <h2 class="rd-card__title" id="install-script-title">Install script — “{{ $selectedStrategy->name }}”</h2>
                    </div>
                </div>
                <div class="rd-card__body rd-stack rd-stack--md">
                    <div class="rd-callout rd-callout--warning">
                        <i class="ri-shield-keyhole-line" aria-hidden="true"></i>
                        <p>Run these commands as administrator or root on an installed client. They apply the selected strategy at deploy time. Windows output is PowerShell. @if ($unlockPin !== '') The unlock PIN is included first. @endif</p>
                    </div>
                    @php
                        $scriptIcons = [
                            'Linux' => 'ri-ubuntu-fill',
                            'macOS' => 'ri-apple-fill',
                            'Windows' => 'ri-windows-fill',
                        ];
                    @endphp
                    @foreach ($installScript as $os => $script)
                        @if ($script !== '')
                            @php
                                $scriptId = 'script-'.Str::slug($os);
                            @endphp
                            <div class="rd-config-output">
                                <div class="rd-config-output__header">
                                    <label class="rd-label" for="{{ $scriptId }}"><i class="{{ $scriptIcons[$os] }}" aria-hidden="true"></i> {{ $os }}</label>
                                    <button type="button" class="rd-icon-btn rd-copy" data-copy="#{{ $scriptId }}" aria-label="Copy {{ $os }} install script" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                                </div>
                                <textarea class="rd-code-output rd-code-output--tall rd-mono" readonly id="{{ $scriptId }}">{{ $script }}</textarea>
                            </div>
                        @endif
                    @endforeach
                </div>
            </section>
        @endif

        @if ($pinCommands && ! $selectedStrategy)
            <section class="rd-card rd-card--quiet" aria-labelledby="unlock-pin-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">One-time client command</p>
                        <h2 class="rd-card__title" id="unlock-pin-title">Default unlock PIN</h2>
                    </div>
                    <code>--set-unlock-pin</code>
                </div>
                <div class="rd-card__body rd-stack rd-stack--md">
                    <p class="rd-help">Run once as administrator or root. The PIN is encrypted per device and cannot be pushed by a strategy. The Windows command uses PowerShell.</p>
                    @php
                        $pinIcons = ['Windows' => 'ri-windows-fill', 'macOS' => 'ri-apple-fill', 'Linux' => 'ri-ubuntu-fill'];
                    @endphp
                    @foreach ($pinCommands as $os => $command)
                        @php
                            $pinId = 'pin-'.Str::slug($os);
                        @endphp
                        <div class="rd-config-output">
                            <div class="rd-config-output__header">
                                <label class="rd-label" for="{{ $pinId }}"><i class="{{ $pinIcons[$os] }}" aria-hidden="true"></i> {{ $os }}</label>
                                <button type="button" class="rd-icon-btn rd-copy" data-copy="#{{ $pinId }}" aria-label="Copy {{ $os }} unlock PIN command" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                            </div>
                            <textarea class="rd-code-output rd-mono" readonly id="{{ $pinId }}">{{ $command }}</textarea>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($configString)
            <section class="rd-stack rd-stack--md" aria-labelledby="distribution-title">
                <div class="rd-page-header rd-page-header--section">
                    <div class="rd-page-header__copy">
                        <p class="rd-page-header__eyebrow">Steps 2 &amp; 3</p>
                        <h2 class="rd-page-header__title" id="distribution-title">Generated deployment formats</h2>
                        <p class="rd-page-header__description">Choose the format that matches each device and rollout path.</p>
                    </div>
                    <div class="rd-page-header__actions"><span class="rd-badge rd-badge--online"><span class="dot" aria-hidden="true"></span> Ready to distribute</span></div>
                </div>

                <div class="rd-config-layout">
                    <div class="rd-stack rd-stack--md">
                        <article class="rd-card rd-card--quiet">
                            <div class="rd-card__header"><div><p class="rd-card__eyebrow">Desktop import</p><h3 class="rd-card__title">Config string</h3></div></div>
                            <div class="rd-card__body rd-stack rd-stack--sm">
                                <p class="rd-help">Paste into <strong>Settings → Network → ID/Relay server → Import Server Config</strong>, or pass it to <code>rustdesk --config</code>.</p>
                                <div class="rd-config-output">
                                    <div class="rd-config-output__header"><label class="visually-hidden" for="cfgString">Config string</label><button type="button" class="rd-icon-btn rd-copy" data-copy="#cfgString" aria-label="Copy config string" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button></div>
                                    <textarea class="rd-code-output rd-mono" readonly id="cfgString">{{ $configString }}</textarea>
                                </div>
                            </div>
                        </article>

                        <article class="rd-card rd-card--quiet">
                            <div class="rd-card__header"><div><p class="rd-card__eyebrow">Existing installation</p><h3 class="rd-card__title">Command line</h3></div><code>--config</code></div>
                            <div class="rd-card__body rd-stack rd-stack--md">
                                @php
                                    $commandIcons = ['Windows' => 'ri-windows-fill', 'macOS' => 'ri-apple-fill', 'Linux' => 'ri-ubuntu-fill'];
                                    $commands = [
                                        'Windows' => '"%ProgramFiles%\\RustDesk\\rustdesk.exe" --config '.$configString,
                                        'macOS' => '/Applications/RustDesk.app/Contents/MacOS/rustdesk --config '.$configString,
                                        'Linux' => 'rustdesk --config '.$configString,
                                    ];
                                @endphp
                                @foreach ($commands as $os => $command)
                                    @php
                                        $commandId = 'command-'.Str::slug($os);
                                    @endphp
                                    <div class="rd-config-output">
                                        <div class="rd-config-output__header">
                                            <label class="rd-label" for="{{ $commandId }}"><i class="{{ $commandIcons[$os] }}" aria-hidden="true"></i> {{ $os }}</label>
                                            <button type="button" class="rd-icon-btn rd-copy" data-copy="#{{ $commandId }}" aria-label="Copy {{ $os }} config command" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                                        </div>
                                        <textarea class="rd-code-output rd-mono" readonly id="{{ $commandId }}">{{ $command }}</textarea>
                                    </div>
                                @endforeach
                            </div>
                        </article>

                        <article class="rd-card rd-card--quiet">
                            <div class="rd-card__header"><div><p class="rd-card__eyebrow">Windows first run</p><h3 class="rd-card__title">Renamed installer</h3></div></div>
                            <div class="rd-card__body rd-stack rd-stack--sm">
                                @if ($installer)
                                    <p class="rd-help">Rename the downloaded <code>rustdesk-*.exe</code> to this filename and run it. RustDesk keeps a file-name preset at the top of the client: it is used for the connection and shown in <strong>About</strong>, but it appears under <strong>Settings → Network</strong> only after the client is <em>installed</em> from that renamed file.</p>
                                    <div class="rd-config-output">
                                        <div class="rd-config-output__header"><label class="visually-hidden" for="cfgInstaller">Installer filename</label><button type="button" class="rd-icon-btn rd-copy" data-copy="#cfgInstaller" aria-label="Copy installer filename" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button></div>
                                        <textarea class="rd-code-output rd-mono" readonly id="cfgInstaller">{{ $installer }}</textarea>
                                    </div>
                                    <p class="rd-help">This name carries the ID server, the public key, the relay server and the API server, encoded the same way as the config string above. RustDesk reads it while the renamed file runs and, on install, writes those values into the client's settings.</p>
                                @else
                                    <div class="rd-callout rd-callout--warning" role="alert">
                                        <i class="ri-error-warning-line" aria-hidden="true"></i>
                                        <p>{{ implode(' ', $installerProblems) }} Use the config string or the <code>--config</code> command above instead — both carry the same values without a file name's restrictions.</p>
                                    </div>
                                @endif
                            </div>
                        </article>
                    </div>

                    <aside class="rd-card rd-config-qr" aria-labelledby="mobile-qr-title">
                        <div class="rd-card__header"><div><p class="rd-card__eyebrow">Mobile import</p><h3 class="rd-card__title" id="mobile-qr-title">Scan QR code</h3></div></div>
                        <div class="rd-card__body">
                            <div class="rd-config-qr__frame">{!! $qrSvg !!}</div>
                            <p class="rd-help">In the mobile app, choose <strong>＋</strong> and scan to import this server configuration.</p>
                        </div>
                    </aside>
                </div>
            </section>
        @else
            <div class="rd-empty">
                <i class="ri-qr-code-line rd-empty__icon" aria-hidden="true"></i>
                <p class="rd-empty__title">Nothing to generate yet</p>
                <p class="rd-empty__body">Fill in the ID server above (or set <code>RUSTDESK_ID_SERVER</code> in the environment) and the install commands, QR code and installer name appear here.</p>
            </div>
        @endif

        @include('admin.partials.glossary')
    </div>
@endsection
