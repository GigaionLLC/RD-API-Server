@extends('layouts.admin')
@section('title', 'Available client options')

@section('content')
    @php
        $selectedKeys = $selection['include'];
        $hasOutput = false;
        foreach ((array) $output as $osSection) {
            if (($osSection['blocks'] ?? []) !== []) {
                $hasOutput = true;
            }
        }
        $osIcons = [
            'windows' => 'ri-windows-fill',
            'linux' => 'ri-ubuntu-fill',
            'macos' => 'ri-apple-fill',
        ];
        $changeBadges = [
            \App\Services\ClientConfigBuilder::CHANGE_ADD => 'rd-badge--info',
            \App\Services\ClientConfigBuilder::CHANGE_CHANGE => 'rd-badge--warning',
            \App\Services\ClientConfigBuilder::CHANGE_REMOVE => 'rd-badge--danger',
            \App\Services\ClientConfigBuilder::CHANGE_UNCHANGED => 'rd-badge--muted',
            \App\Services\ClientConfigBuilder::CHANGE_NOT_SET => 'rd-badge--muted',
        ];
        $compareFileLabels = [
            'settings' => 'RustDesk2.toml — device settings',
            'local' => 'RustDesk_local.toml — this user',
            'display' => 'RustDesk_default.toml — this user\'s defaults',
        ];
        $compareOpen = $comparison !== null || $errors->has('current_config') || $errors->has('current_config_file');
        $compareFile = (string) old('current_config_file', $comparison['tier'] ?? 'settings');
    @endphp

    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                <div class="rd-breadcrumb" aria-label="Breadcrumb">Policies &amp; Rollout / Client Config / Available options</div>
                <p class="rd-page-header__eyebrow">Builder</p>
                <h1 class="rd-page-header__title">Available options</h1>
                <p class="rd-page-header__description">Every option the RustDesk client defines, the route that actually applies it, and the commands or file edits a user can run by hand. The server cannot push these itself.</p>
            </div>
        </header>

        @include('admin.client_config.subnav', ['clientConfigPage' => 'options'])

        @if ($output !== null)
            @if ($hasOutput)
                <section class="rd-stack rd-stack--md" id="builder-output" aria-labelledby="builder-output-title">
                    <div class="rd-page-header rd-page-header--section">
                        <div class="rd-page-header__copy">
                            <p class="rd-page-header__eyebrow">Generated</p>
                            <h2 class="rd-page-header__title" id="builder-output-title">Commands and file edits</h2>
                            <p class="rd-page-header__description">Copy the block for the operating system you are on and run it on the client. Each block covers one config layer.</p>
                        </div>
                    </div>

                    <div class="rd-stack rd-stack--md">
                        @foreach ($output as $os => $section)
                            @if ($section['blocks'] !== [])
                                <section class="rd-card" aria-labelledby="builder-{{ $os }}-title">
                                    <div class="rd-card__header">
                                        <div>
                                            <p class="rd-card__eyebrow"><i class="{{ $osIcons[$os] ?? 'ri-computer-line' }}" aria-hidden="true"></i> {{ $section['label'] }}</p>
                                            <h3 class="rd-card__title" id="builder-{{ $os }}-title">{{ $section['label'] }} output</h3>
                                        </div>
                                    </div>
                                    <div class="rd-card__body rd-stack rd-stack--md">
                                        <ul class="rd-path-list">
                                            @foreach ($section['paths'] as $path)
                                                <li>{{ $path }}</li>
                                            @endforeach
                                        </ul>

                                        @if ($section['secret_warning'])
                                            <div class="rd-callout rd-callout--warning" role="alert">
                                                <i class="ri-shield-keyhole-line" aria-hidden="true"></i>
                                                <p>{{ $section['secret_warning'] }}</p>
                                            </div>
                                        @endif

                                        @foreach ($section['blocks'] as $block)
                                            @php
                                                $blockId = 'builder-'.$os.'-'.$block['tier'];
                                            @endphp
                                            <div class="rd-config-output">
                                                <div class="rd-config-output__header">
                                                    <span>{{ $block['title'] }}</span>
                                                    <button type="button" class="rd-icon-btn rd-copy" data-copy="#{{ $blockId }}" aria-label="Copy {{ $section['label'] }} {{ $block['title'] }}" title="Copy"><i class="ri-file-copy-line" aria-hidden="true"></i></button>
                                                </div>
                                                <pre class="rd-code-block" id="{{ $blockId }}" tabindex="0"><code>{{ $block['body'] }}</code></pre>
                                            </div>
                                            <p class="rd-help">{{ $block['intro'] }}</p>
                                            @foreach ($block['notes'] as $note)
                                                <p class="rd-help">{{ $note }}</p>
                                            @endforeach
                                        @endforeach
                                    </div>
                                </section>
                            @endif
                        @endforeach
                    </div>
                </section>
            @else
                <div class="rd-callout rd-callout--info" role="status">
                    <i class="ri-information-line" aria-hidden="true"></i>
                    <p>No option was selected, so there is nothing to run. Tick <strong>Include</strong> next to the options you want and generate again.</p>
                </div>
            @endif
        @endif

        @if ($comparison !== null)
            <section class="rd-stack rd-stack--md" id="builder-comparison" aria-labelledby="builder-comparison-title">
                <div class="rd-page-header rd-page-header--section">
                    <div class="rd-page-header__copy">
                        <p class="rd-page-header__eyebrow">Compared</p>
                        <h2 class="rd-page-header__title" id="builder-comparison-title">What this would change in {{ $comparison['file'] }}</h2>
                        <p class="rd-page-header__description">The selected keys that live in {{ $comparison['file'] }}, with the value the pasted file holds now and the value the output above would set. An empty new value removes the key, so the client falls back to its own default.</p>
                    </div>
                </div>

                <div class="rd-card rd-card--flush">
                    <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Selected keys compared with the pasted file">
                        <table class="rd-table rd-table--compact" id="builderDiff">
                            <caption class="visually-hidden">Selected keys of {{ $comparison['file'] }}: the current value, the new value and the change</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Key</th>
                                    <th scope="col">Current value</th>
                                    <th scope="col">New value</th>
                                    <th scope="col">Change</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($comparison['rows'] as $row)
                                    <tr data-diff-row data-key="{{ $row['key'] }}">
                                        <td class="rd-table__primary">
                                            <code class="rd-code">{{ $row['key'] }}</code>
                                            <p class="rd-help">{{ $row['label'] }}</p>
                                        </td>
                                        <td><code class="rd-code">{{ $row['current'] }}</code></td>
                                        <td><code class="rd-code">{{ $row['new'] }}</code></td>
                                        <td><span class="rd-badge {{ $changeBadges[$row['change']] ?? 'rd-badge--muted' }}">{{ $row['change'] }}</span></td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="4">
                                            <p class="rd-help">No selected key lives in {{ $comparison['file'] }}. Select a key of that tier, or paste another file.</p>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if ($comparison['unknown'] !== [] || $comparison['unknown_hidden'] > 0 || $comparison['foreign'] !== [] || $comparison['unparsed'] > 0)
                    <div class="rd-card">
                        <div class="rd-card__header">
                            <div>
                                <p class="rd-card__eyebrow">Not compared</p>
                                <h3 class="rd-card__title">The rest of the pasted file</h3>
                            </div>
                        </div>
                        <div class="rd-card__body rd-stack rd-stack--sm">
                            @if ($comparison['unknown'] !== [])
                                <div>
                                    <p class="rd-label">Keys the catalog does not know</p>
                                    <p class="rd-help">Names only: these are in the pasted <code class="rd-code">[options]</code> table but in no RustDesk 1.5.5 key list, so nothing here sets them.</p>
                                    <p class="rd-key-list">
                                        @foreach ($comparison['unknown'] as $unknownKey)
                                            <code class="rd-code">{{ $unknownKey }}</code>
                                        @endforeach
                                    </p>
                                </div>
                            @endif
                            @if ($comparison['unknown_hidden'] > 0)
                                <p class="rd-help">{{ $comparison['unknown_hidden'] }} further {{ $comparison['unknown_hidden'] === 1 ? 'name is' : 'names are' }} not shown, because {{ $comparison['unknown_hidden'] === 1 ? 'it is' : 'they are' }} not shaped like an option key.</p>
                            @endif
                            @if ($comparison['foreign'] !== [])
                                <div>
                                    <p class="rd-label">Keys that live in another file</p>
                                    <ul class="rd-compare-list">
                                        @foreach ($comparison['foreign'] as $entry)
                                            <li><code class="rd-code">{{ $entry['key'] }}</code> lives in {{ $entry['file'] }}, has no effect here.</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            @if ($comparison['unparsed'] > 0)
                                <p class="rd-help">{{ $comparison['unparsed'] }} {{ $comparison['unparsed'] === 1 ? 'line' : 'lines' }} inside <code class="rd-code">[options]</code> could not be read as <code class="rd-code">key = "value"</code> and {{ $comparison['unparsed'] === 1 ? 'was' : 'were' }} skipped.</p>
                            @endif
                        </div>
                    </div>
                @endif
            </section>
        @endif

        <section class="rd-card" aria-labelledby="option-legend-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Legend</p>
                    <h2 class="rd-card__title" id="option-legend-title">What each apply route means</h2>
                </div>
            </div>
            <div class="rd-card__body">
                <dl class="rd-legend">
                    <div class="rd-legend__item">
                        <dt>Strategy</dt>
                        <dd>Pushed to devices by a strategy.</dd>
                    </div>
                    <div class="rd-legend__item">
                        <dt><code class="rd-code">--option</code></dt>
                        <dd>Run on an installed client as administrator or root.</dd>
                    </div>
                    <div class="rd-legend__item">
                        <dt>Local / default TOML</dt>
                        <dd>Per-user file on the viewing computer.</dd>
                    </div>
                    <div class="rd-legend__item">
                        <dt>Custom-built client only</dt>
                        <dd>Needs a signed custom client; this server cannot change it.</dd>
                    </div>
                </dl>
                <p class="rd-help">Built-in and "not in 1.5.5" keys are listed but never emitted: only a signed custom-built client can carry them.</p>
            </div>
        </section>

        <section class="rd-card rd-card--quiet" aria-labelledby="option-filters-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Filters</p>
                    <h2 class="rd-card__title" id="option-filters-title">Narrow the list</h2>
                </div>
                <p class="rd-muted rd-nowrap" id="optionCount" aria-live="polite">{{ count($rows) }} of {{ count($rows) }} options</p>
            </div>
            <div class="rd-card__body rd-stack rd-stack--sm">
                <div class="rd-toolbar" role="search" aria-label="Filter client options">
                    <div class="rd-toolbar__group rd-grow">
                        <label class="visually-hidden" for="optionSearch">Search by label or key</label>
                        <input class="rd-input rd-toolbar__search" id="optionSearch" type="search" value="{{ $filters['q'] }}" placeholder="Search label or key" autocomplete="off">
                        <label class="visually-hidden" for="optionTier">Filter by tier</label>
                        <select class="rd-select rd-toolbar__control" id="optionTier">
                            <option value="">All tiers</option>
                            @foreach ($tierLabels as $tierValue => $tierLabel)
                                <option value="{{ $tierValue }}" @selected($filters['tier'] === $tierValue)>{{ $tierLabel }}</option>
                            @endforeach
                        </select>
                        <label class="visually-hidden" for="optionRoute">Filter by apply route</label>
                        <select class="rd-select rd-toolbar__control" id="optionRoute">
                            <option value="">All apply routes</option>
                            @foreach ($routeLabels as $routeValue => $routeLabel)
                                <option value="{{ $routeValue }}" @selected($filters['route'] === $routeValue)>{{ $routeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rd-toolbar__group">
                        <label class="rd-check"><input type="checkbox" id="optionDeny" @checked($filters['deny'])><span>Deny-listed only</span></label>
                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.client-config.options') }}">Reset filters</a>
                    </div>
                </div>
                <p class="rd-help">Filters run in this page. Without JavaScript the table below still lists every option, and the form still works.</p>
            </div>
        </section>

        <form method="POST" action="{{ route('admin.client-config.build') }}" class="rd-stack rd-stack--md" id="builderForm">
            @csrf

            @if ($errors->any())
                <div class="rd-callout rd-callout--danger" id="builderErrors" role="alert" tabindex="-1">
                    <i class="ri-error-warning-line" aria-hidden="true"></i>
                    <div>
                        <p><strong>The selection could not be generated.</strong> Review the following:</p>
                        <ul class="mb-0">
                            @foreach ($errors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            <div class="rd-builder-bar">
                <p class="rd-builder-bar__count" id="builderCount" aria-live="polite">{{ count($selectedKeys) }} selected</p>
                <button type="submit" class="rd-btn rd-btn--primary">
                    <i class="ri-terminal-line" aria-hidden="true"></i> Generate commands
                </button>
            </div>

            {{-- Optional compare step. The textarea is never filled in again: the paste is read in
                 the request that reported the diff and is never stored, logged or flashed back. --}}
            <details class="rd-card rd-card--quiet rd-compare" id="builderCompare" @if ($compareOpen) open @endif>
                <summary class="rd-compare__summary">
                    <i class="ri-file-diff-line" aria-hidden="true"></i>
                    <span>Compare with a client's current config</span>
                    <span class="rd-compare__optional">Optional</span>
                </summary>
                <div class="rd-card__body rd-stack rd-stack--sm">
                    <div class="rd-field">
                        <label class="rd-label" for="currentConfigFile">Which file is it?</label>
                        <select class="rd-select" id="currentConfigFile" name="current_config_file">
                            @foreach ($compareFiles as $tier)
                                <option value="{{ $tier }}" @selected($compareFile === $tier)>{{ $compareFileLabels[$tier] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="rd-field">
                        <label class="rd-label" for="currentConfig">File contents</label>
                        <textarea class="rd-textarea" id="currentConfig" name="current_config" rows="10" spellcheck="false" autocomplete="off" aria-describedby="currentConfigHelp currentConfigLimits"></textarea>
                        <p class="rd-help" id="currentConfigHelp">Paste the file's contents. Never paste RustDesk.toml: it holds the device ID, password and keys.</p>
                        <p class="rd-help" id="currentConfigLimits">At most 64 KiB and 2,000 lines of the <code class="rd-code">[options]</code> table are read. Nothing is stored, and the paste is not shown again.</p>
                    </div>
                </div>
            </details>

            <section class="rd-card rd-card--flush" aria-labelledby="option-table-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Catalog</p>
                        <h2 class="rd-card__title" id="option-table-title">Client options</h2>
                    </div>
                    <p class="rd-muted rd-nowrap">{{ count($rows) }} keys</p>
                </div>
                <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Client option catalog">
                    <table class="rd-table rd-table--compact">
                        <caption class="visually-hidden">Every RustDesk client option, sorted by tier then key</caption>
                        <thead>
                            <tr>
                                <th scope="col">Include</th>
                                <th scope="col">Option</th>
                                <th scope="col">Key</th>
                                <th scope="col">Value</th>
                                <th scope="col">Tier</th>
                                <th scope="col">Apply routes</th>
                                <th scope="col">Notices</th>
                                <th scope="col">Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php
                                    $key = $row['key'];
                                    $isIncluded = in_array($key, $selectedKeys, true);
                                    $isLocked = $row['full_admin_only'] && ! $canSetFullAdminOnly;
                                    // The same helper the Strategy editor uses, so both pages print the
                                    // same "RustDesk X+" badge for the same keys.
                                    $needsClient = \App\Support\ClientOptionCatalog::needsNewerThanFloor($key);
                                    // A secret is never rendered back into the form, whatever the catalog or the request says.
                                    $current = $row['sensitive'] ? '' : (string) ($selection['values'][$key] ?? $row['default'] ?? '');
                                    $example = $row['sensitive'] ? '' : (string) ($row['example'] ?? '');
                                @endphp
                                <tr data-option-row
                                    data-key="{{ $key }}"
                                    data-label="{{ $row['label'] }}"
                                    data-tier="{{ $row['tier'] }}"
                                    data-routes="{{ implode(' ', $row['routes']) }}"
                                    data-deny="{{ $row['deny_listed_since'] ? '1' : '0' }}">
                                    <td>
                                        @if (! $row['settable'])
                                            <span class="rd-muted">{{ $row['tier'] === 'builtin' ? 'Custom-built client only' : 'Not settable' }}</span>
                                        @else
                                            <label class="rd-check">
                                                <input type="checkbox" name="include[]" value="{{ $key }}" data-builder-include @checked($isIncluded) @disabled($isLocked)>
                                                <span class="visually-hidden">Include {{ $row['label'] }}</span>
                                            </label>
                                        @endif
                                    </td>
                                    <td class="rd-table__primary">
                                        {{ $row['label'] }}
                                        @if ($isLocked)
                                            <p class="rd-help">Only a full administrator can set this.</p>
                                        @endif
                                    </td>
                                    <td><code class="rd-code">{{ $key }}</code></td>
                                    <td>
                                        @if (! $row['settable'])
                                            <span class="rd-muted">—</span>
                                        @else
                                            <label class="visually-hidden" for="option-value-{{ $key }}">Value for {{ $row['label'] }}</label>
                                            @if ($row['value'] === 'bool')
                                                <select class="rd-select rd-builder-control" id="option-value-{{ $key }}" name="values[{{ $key }}]" data-builder-value @disabled($isLocked)>
                                                    <option value="" @selected($current === '')>Not set (remove)</option>
                                                    <option value="Y" @selected($current === 'Y')>Y — on</option>
                                                    <option value="N" @selected($current === 'N')>N — off</option>
                                                </select>
                                            @elseif ($row['value'] === 'choice')
                                                <select class="rd-select rd-builder-control" id="option-value-{{ $key }}" name="values[{{ $key }}]" data-builder-value @disabled($isLocked)>
                                                    @foreach ($row['choices'] as $choiceValue => $choiceLabel)
                                                        <option value="{{ $choiceValue }}" @selected($current === (string) $choiceValue)>{{ $choiceLabel }}</option>
                                                    @endforeach
                                                </select>
                                            @elseif ($row['sensitive'])
                                                <input class="rd-input rd-builder-control" type="password" autocomplete="off" id="option-value-{{ $key }}" name="values[{{ $key }}]" value="" data-builder-value @disabled($isLocked)>
                                            @elseif ($row['value'] === 'number')
                                                <input class="rd-input rd-builder-control" type="text" inputmode="decimal" id="option-value-{{ $key }}" name="values[{{ $key }}]" value="{{ $current }}" placeholder="{{ $example }}" data-builder-value @disabled($isLocked)>
                                            @else
                                                <input class="rd-input rd-builder-control" type="text" id="option-value-{{ $key }}" name="values[{{ $key }}]" value="{{ $current }}" placeholder="{{ $example }}" data-builder-value @disabled($isLocked)>
                                            @endif

                                            @if ($row['sensitive'])
                                                <p class="rd-help">Never filled in again: this option holds a credential.</p>
                                            @endif
                                            @if ($row['default'] !== null)
                                                <p class="rd-help">Default: <code class="rd-code">{{ $row['default'] }}</code>@if ($row['default_note']) {{ $row['default_note'] }}@endif</p>
                                            @elseif ($row['default_note'])
                                                <p class="rd-help">{{ $row['default_note'] }}</p>
                                            @endif
                                            @if ($row['example'] !== null)
                                                <p class="rd-help">Example: <code class="rd-code">{{ $row['example'] }}</code></p>
                                            @endif
                                        @endif
                                    </td>
                                    <td>{{ $tierLabels[$row['tier']] ?? $row['tier'] }}</td>
                                    <td>
                                        @forelse ($row['routes'] as $route)
                                            @if (! $loop->first)<span class="rd-muted" aria-hidden="true"> · </span>@endif
                                            @if ($route === \App\Support\ClientOptionCatalog::ROUTE_OPTION_CLI)
                                                <code class="rd-code">{{ $routeLabels[$route] }}</code>
                                            @else
                                                {{ $routeLabels[$route] ?? $route }}
                                            @endif
                                        @empty
                                            <span class="rd-muted">No route</span>
                                        @endforelse
                                    </td>
                                    <td>
                                        <div class="rd-option-flags">
                                            @if ($row['deny_listed_since'])
                                                <span class="rd-badge rd-badge--warning">Ignored in server pushes since {{ $row['deny_listed_since'] }}</span>
                                            @endif
                                            @if ($row['sensitive'])
                                                <span class="rd-badge rd-badge--danger">Secret value</span>
                                            @endif
                                            @if ($needsClient !== null)
                                                <span class="rd-badge rd-badge--info" title="This setting needs RustDesk {{ $needsClient }} or newer.">RustDesk {{ $needsClient }}+</span>
                                            @endif
                                        </div>
                                        @unless ($row['deny_listed_since'] || $row['sensitive'] || $needsClient !== null)
                                            <span class="rd-muted">—</span>
                                        @endunless
                                    </td>
                                    <td class="rd-help">
                                        {{ $row['note'] ?? '—' }}
                                        @if ($row['source'])
                                            <span class="rd-muted">Source: {{ $row['source'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            <tr data-option-empty hidden>
                                <td colspan="8">
                                    <div class="rd-empty">
                                        <i class="ri-filter-off-line rd-empty__icon" aria-hidden="true"></i>
                                        <p class="rd-empty__title">No option matches these filters</p>
                                        <p class="rd-empty__body">Clear the search, or pick a wider tier or apply route.</p>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </form>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        var $rows = $('[data-option-row]');
        var $count = $('#optionCount');
        var $empty = $('[data-option-empty]');
        var total = $rows.length;

        // Read every filter from its control and every row value from its own data attribute:
        // no catalog or request value is ever serialised into this script.
        function applyFilters() {
            var query = String($('#optionSearch').val() || '').trim().toLowerCase();
            var tier = String($('#optionTier').val() || '');
            var route = String($('#optionRoute').val() || '');
            var denyOnly = $('#optionDeny').is(':checked');
            var shown = 0;

            $rows.each(function () {
                var $row = $(this);
                var label = String($row.attr('data-label') || '').toLowerCase();
                var key = String($row.attr('data-key') || '').toLowerCase();
                var matches = (query === '' || label.indexOf(query) !== -1 || key.indexOf(query) !== -1)
                    && (tier === '' || String($row.attr('data-tier') || '') === tier)
                    && (route === '' || String($row.attr('data-routes') || '').split(' ').indexOf(route) !== -1)
                    && (!denyOnly || String($row.attr('data-deny') || '0') === '1');

                $row.prop('hidden', !matches);
                if (matches) { shown += 1; }
            });

            $empty.prop('hidden', shown !== 0);
            $count.text(shown + ' of ' + total + ' options');
        }

        $('#optionSearch').on('input', applyFilters);
        $('#optionTier, #optionRoute, #optionDeny').on('change', applyFilters);

        applyFilters();

        // Builder: editing a value includes its row, so the checkbox is never the only way in.
        function updateBuilderCount() {
            var selected = $('#builderForm [data-builder-include]:checked').length;
            $('#builderCount').text(selected + ' selected');
        }

        $('#builderForm').on('input change', '[data-builder-value]', function () {
            $(this).closest('[data-option-row]').find('[data-builder-include]').prop('checked', true);
            updateBuilderCount();
        });

        $('#builderForm').on('change', '[data-builder-include]', updateBuilderCount);

        $('#builderForm').on('submit', function (event) {
            if ($('#builderForm [data-builder-include]:checked').length === 0) {
                event.preventDefault();
                RD.toast('Select at least one option first.', 'error');
            }
        });

        updateBuilderCount();

        // A rejected submission reopens with the error summary focused, as the design system asks.
        if ($('#builderErrors').length) {
            $('#builderErrors').trigger('focus');
        }
    });
</script>
@endpush
