@extends('layouts.admin')
@section('title', 'Edit device policy')

@php
    use App\Models\StrategyAssignment;
    use App\Support\ClientOptionCatalog;

    $current = $strategy->options ?? [];
    $customOptions = $customOptions ?? [];
    $optionStates = $optionStates ?? [];
    // Devices per ignored-key impact (App\Services\DenyListedKeyImpact): one grouped query.
    $denyListImpact = $denyListImpact ?? ['total' => 0, 'unknown' => 0, 'affected' => []];
    $canEdit = auth()->user()->hasPermission('strategies.edit');
    $targetLabels = [
        StrategyAssignment::TARGET_DEVICE => 'Device',
        StrategyAssignment::TARGET_USER => 'User',
        StrategyAssignment::TARGET_DEVICE_GROUP => 'Device Group',
    ];

@endphp

@section('content')
    @include('admin.partials.flash')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.strategies.index', 'leaf' => $strategy->name])
                <p class="rd-page-header__eyebrow">Client policy</p>
                <h1 class="rd-page-header__title">{{ $strategy->name }}</h1>
                <p class="rd-page-header__description">{{ $canEdit ? 'The RustDesk client options this policy pushes, and which devices, owners or groups receive it. A value you set here always wins; leave a key alone and the client keeps its own default.' : 'The RustDesk client options this policy pushes, and who receives it.' }}</p>
            </div>
            <div class="rd-page-header__actions">
                <span class="rd-badge rd-badge--{{ $strategy->enabled ? 'online' : 'muted' }}">
                    <span class="dot" aria-hidden="true"></span>{{ $strategy->enabled ? 'Enabled' : 'Disabled' }}
                </span>
                <a href="{{ route('admin.strategies.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back to device policies</a>
            </div>
        </header>

        <section class="rd-card" aria-labelledby="strategy-settings-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Configuration</p>
                    <h2 class="rd-card__title" id="strategy-settings-title">Client settings</h2>
                </div>
            </div>
            <div class="rd-card__body">
                @unless ($canEdit)
                    <div class="rd-callout rd-callout--info"><i class="ri-eye-line" aria-hidden="true"></i><p>You have view-only access to strategies.</p></div>
                @endunless
                <form class="rd-liveform rd-stack rd-stack--md" id="strategyForm" data-url="{{ route('admin.strategies.update', $strategy) }}" data-method="PUT">
                    <div class="rd-form-grid rd-form-grid--3">
                        <div class="rd-field">
                            <label class="rd-label" for="name">Name</label>
                            <input class="rd-input" id="name" name="name" value="{{ $strategy->name }}" required @disabled(! $canEdit)>
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="note">Note</label>
                            <input class="rd-input" id="note" name="note" value="{{ $strategy->note }}" @disabled(! $canEdit)>
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="enabled">Status</label>
                            <select class="rd-select" id="enabled" name="enabled" @disabled(! $canEdit)>
                                <option value="1" @selected($strategy->enabled)>Enabled</option>
                                <option value="0" @selected(! $strategy->enabled)>Disabled</option>
                            </select>
                        </div>
                    </div>

                    <div class="rd-callout rd-callout--info">
                        <i class="ri-information-line" aria-hidden="true"></i>
                        <div>
                            <strong>Default means the client stays in control.</strong>
                            <p>Only changed values are pushed. These values remain user-editable client defaults; locked override settings require a signed custom client.</p>
                            <p>A pushed value stays editable on the device. Hiding a settings page so users cannot change it is a <strong>Custom-built client</strong> setting (see that tab): public RustDesk releases cannot be locked down by a server.</p>
                        </div>
                    </div>

                    <div class="rd-strategy-editor">
                        <div class="rd-strategy-editor__nav" role="tablist" aria-label="Strategy setting categories" aria-orientation="vertical">
                            @foreach ($tabs as $i => $tab)
                                <button type="button"
                                        class="rd-strategy-tab @if($i === 0) is-active @endif"
                                        id="strategy-tab-{{ $tab['key'] }}"
                                        role="tab"
                                        aria-selected="{{ $i === 0 ? 'true' : 'false' }}"
                                        aria-controls="strategy-pane-{{ $tab['key'] }}"
                                        tabindex="{{ $i === 0 ? '0' : '-1' }}"
                                        data-tab="{{ $tab['key'] }}">
                                    <i class="{{ $tab['icon'] ?? 'ri-settings-3-line' }}" aria-hidden="true"></i>
                                    <span>{{ $tab['label'] }}</span>
                                </button>
                            @endforeach
                            <button type="button"
                                    class="rd-strategy-tab"
                                    id="strategy-tab-custom"
                                    role="tab"
                                    aria-selected="false"
                                    aria-controls="strategy-pane-custom"
                                    tabindex="-1"
                                    data-tab="custom">
                                <i class="ri-terminal-box-line" aria-hidden="true"></i><span>Custom</span>
                            </button>
                        </div>

                        <div class="rd-strategy-editor__body">
                            <p class="rd-help">Badges show the RustDesk version a setting needs, when newer than {{ ClientOptionCatalog::SUPPORTED_FLOOR }}, and settings the client ignores when a server pushes them.</p>
                            <div class="rd-toolbar rd-strategy-toolbar" aria-label="Bulk controls for the current category">
                                <div class="rd-toolbar__group">
                                    <span class="rd-muted">Apply to this category:</span>
                                    @if ($canEdit)
                                    <button type="button" class="rd-btn rd-btn--ghost" data-setall="Y"><i class="ri-toggle-line" aria-hidden="true"></i> All on</button>
                                    <button type="button" class="rd-btn rd-btn--ghost" data-setall="N"><i class="ri-toggle-line" aria-hidden="true"></i> All off</button>
                                    <button type="button" class="rd-btn rd-btn--ghost" data-setall="D"><i class="ri-restart-line" aria-hidden="true"></i> All default</button>
                                    @else
                                        <span class="rd-muted">View only</span>
                                    @endif
                                </div>
                            </div>

                            @foreach ($tabs as $i => $tab)
                                <div class="rd-strategy-pane @if($i === 0) is-active @endif"
                                     id="strategy-pane-{{ $tab['key'] }}"
                                     role="tabpanel"
                                     aria-labelledby="strategy-tab-{{ $tab['key'] }}"
                                     data-pane="{{ $tab['key'] }}"
                                     @if($i !== 0) hidden @endif>
                                    <div class="rd-stack rd-stack--md">
                                        @if (($tab['kind'] ?? null) === \App\Support\StrategyEditorTabs::CUSTOM_CLIENT)
                                            <div class="rd-callout rd-callout--warning" data-inert-tab="custom-client">
                                                <i class="ri-hammer-line" aria-hidden="true"></i>
                                                <div>
                                                    <p><strong>Custom-built client only.</strong> These settings only take effect in a custom-built RustDesk client, where they are compiled into the client's own configuration. Public RustDesk releases ignore them, and a server cannot push them &mdash; values saved here are kept with this policy but never sent to devices.</p>
                                                    <p><a class="rd-btn rd-btn--ghost" href="{{ route('admin.strategies.custom-client-export', $strategy) }}"><i class="ri-download-2-line" aria-hidden="true"></i> Export for custom client</a>
                                                        <span class="rd-muted">A JSON list of the values set here, for whoever builds the client. Secret values are left out.</span></p>
                                                </div>
                                            </div>
                                        @elseif (($tab['kind'] ?? null) === \App\Support\StrategyEditorTabs::ON_DEVICE)
                                            @php
                                                $onDeviceKeys = [];
                                                foreach ($tab['sections'] as $onDeviceSection) {
                                                    foreach ($onDeviceSection['options'] as $onDeviceOption) {
                                                        $onDeviceKeys[] = (string) $onDeviceOption['key'];
                                                    }
                                                }
                                            @endphp
                                            <div class="rd-callout rd-callout--info" data-inert-tab="on-device">
                                                <i class="ri-computer-line" aria-hidden="true"></i>
                                                <div>
                                                    <p><strong>Set on the device.</strong> Public RustDesk clients support these settings, but only in each user's own settings files on the device &mdash; a server push does not change them. Values saved here are kept with this policy but never sent to devices.</p>
                                                    <p><a class="rd-btn rd-btn--ghost" href="{{ route('admin.client-config.options', ['include' => $onDeviceKeys]) }}"><i class="ri-terminal-box-line" aria-hidden="true"></i> Open in the Client settings builder</a>
                                                        <span class="rd-muted">It generates the per-OS commands that apply them on a device.</span></p>
                                                </div>
                                            </div>
                                        @endif
                                        @foreach ($tab['sections'] as $section)
                                            <section class="rd-strategy-section">
                                                <header class="rd-strategy-section__header">
                                                    <div>
                                                        <h3 class="rd-strategy-section__title">{{ $section['label'] }}</h3>
                                                        @if (!empty($section['help']))
                                                            <p class="rd-strategy-section__help">{{ $section['help'] }}</p>
                                                        @endif
                                                    </div>
                                                </header>
                                                <div class="rd-strategy-section__options">
                                                    @foreach ($section['options'] as $opt)
                                                        @php
                                                            $val = (string) ($current[$opt['key']] ?? '');
                                                            $inputId = 'strategy-opt-'.$opt['key'];
                                                            $state = $optionStates[$opt['key']] ?? ['custom' => false, 'only_y_means_on' => false, 'kept_notice' => null];
                                                            $locked = ! ($canSetFullAdminOnly ?? true) && in_array(strtolower((string) $opt['key']), \App\Services\ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS, true);
                                                            // The RustDesk release this setting needs, when it is newer than the
                                                            // supported floor: one helper for this editor and Client Config → Available
                                                            // options, so the two pages cannot disagree.
                                                            $needsClient = ClientOptionCatalog::needsNewerThanFloor((string) $opt['key']);
                                                            $ignoredSince = $opt['strategy_ignored_since'] ?? null;
                                                            $ignoredSentence = $ignoredSince === null ? null : 'RustDesk '.$ignoredSince.'+ ignores this when pushed by a server; set it at install time with --option or the config string.';
                                                        @endphp
                                                        <div class="rd-strategy-option">
                                                            <div class="rd-strategy-option__label">
                                                                <label for="{{ $inputId }}">
                                                                    <span>{{ $opt['label'] }}</span>
                                                                    <code class="rd-strategy-option__key">{{ $opt['key'] }}</code>
                                                                </label>
                                                                @if ($needsClient !== null || $ignoredSince !== null)
                                                                    <div class="rd-option-flags">
                                                                        @if ($needsClient !== null)
                                                                            <span class="rd-badge rd-badge--info" title="This setting needs RustDesk {{ $needsClient }} or newer.">RustDesk {{ $needsClient }}+</span>
                                                                        @endif
                                                                        @if ($ignoredSince !== null)
                                                                            <span class="rd-badge rd-badge--warning" title="{{ $ignoredSentence }}">
                                                                                Ignored in pushes since {{ $ignoredSince }}
                                                                                <span class="visually-hidden">{{ $ignoredSentence }}</span>
                                                                            </span>
                                                                        @endif
                                                                    </div>
                                                                @endif
                                                                @if ($ignoredSince !== null && $denyListImpact['total'] > 0)
                                                                    @php
                                                                        $impact = $denyListImpact['affected'][$opt['key']] ?? null;
                                                                        $impactDevices = (int) ($impact['devices'] ?? 0);
                                                                    @endphp
                                                                    <p class="rd-strategy-section__help">
                                                                        @if ($impactDevices > 0)
                                                                            {{ number_format($impactDevices) }} of {{ number_format($denyListImpact['total']) }}
                                                                            devices report RustDesk {{ $ignoredSince }} or newer and ignore this key in a push.
                                                                        @else
                                                                            No device reports RustDesk {{ $ignoredSince }} or newer, so pushing it still reaches the whole fleet.
                                                                        @endif
                                                                    </p>
                                                                @endif
                                                                @if (! empty($opt['note']))
                                                                    <p class="rd-strategy-section__help">{{ $opt['note'] }}</p>
                                                                @endif
                                                                @if ($locked)
                                                                    <p class="rd-strategy-section__help">Only a full administrator can change this.</p>
                                                                @endif
                                                                @if ($state['kept_notice'])
                                                                    <p class="rd-strategy-section__help">{{ $state['kept_notice'] }}</p>
                                                                @endif
                                                                @if ($state['custom'])
                                                                    <p class="rd-strategy-section__help">Not a value this control offers; kept exactly as set.</p>
                                                                    @if ($opt['type'] === 'toggle' && $state['only_y_means_on'])
                                                                        <p class="rd-strategy-section__help">RustDesk treats anything other than <code>Y</code> as off for this key.</p>
                                                                    @endif
                                                                @endif
                                                            </div>
                                                            <div class="rd-strategy-option__control">
                                                                @if ($opt['type'] === 'toggle')
                                                                    <select class="rd-select @if($val !== '') rd-opt-set @endif" id="{{ $inputId }}" name="opt[{{ $opt['key'] }}]" @disabled(! $canEdit || $locked)>
                                                                        <option value="" @selected($val === '')>Default</option>
                                                                        <option value="Y" @selected($val === 'Y')>On</option>
                                                                        <option value="N" @selected($val === 'N')>Off</option>
                                                                        @if ($state['custom'])
                                                                            <option value="{{ $val }}" selected>Custom: {{ $val }}</option>
                                                                        @endif
                                                                    </select>
                                                                @elseif ($opt['type'] === 'select')
                                                                    <select class="rd-select @if($val !== '') rd-opt-set @endif" id="{{ $inputId }}" name="opt[{{ $opt['key'] }}]" @disabled(! $canEdit || $locked)>
                                                                        @foreach ($opt['choices'] as $choiceValue => $choiceLabel)
                                                                            <option value="{{ $choiceValue }}" @selected($val === (string) $choiceValue)>{{ $choiceLabel }}</option>
                                                                        @endforeach
                                                                        @if ($state['custom'])
                                                                            <option value="{{ $val }}" selected>Custom: {{ $val }}</option>
                                                                        @endif
                                                                    </select>
                                                                @elseif ($opt['type'] === 'ice')
                                                                    {{-- Presets write into the text field; the field itself is what is saved,
                                                                         so a value the presets cannot express still round-trips. --}}
                                                                    <div class="rd-ice" data-ice data-probe-url="{{ route('admin.strategies.ice-probe', $strategy) }}">
                                                                        <label class="visually-hidden" for="{{ $inputId }}-preset">ICE server preset</label>
                                                                        <select class="rd-select rd-toolbar__control" id="{{ $inputId }}-preset" data-ice-preset @disabled(! $canEdit || $locked)>
                                                                            <option value="default" selected>Client default (built-in public STUN)</option>
                                                                            <option value="public-stun">Public STUN (Cloudflare + Google)</option>
                                                                            <option value="custom-turn">Custom TURN server…</option>
                                                                        </select>
                                                                        <input class="rd-input rd-mono @if($val !== '') rd-opt-set @endif"
                                                                               id="{{ $inputId }}"
                                                                               type="text"
                                                                               name="opt[{{ $opt['key'] }}]"
                                                                               value="{{ $val }}"
                                                                               placeholder="stun:stun.example.com:3478"
                                                                               maxlength="{{ \App\Support\IceServers::MAX_LENGTH }}"
                                                                               autocomplete="off"
                                                                               spellcheck="false"
                                                                               data-ice-input
                                                                               @disabled(! $canEdit || $locked)>
                                                                        @if ($canEdit && $val !== '')
                                                                            <button type="button" class="rd-btn rd-btn--ghost" data-ice-probe>
                                                                                <i class="ri-radar-line" aria-hidden="true"></i> Test STUN
                                                                            </button>
                                                                        @endif
                                                                        <p class="rd-help" data-ice-result role="status" aria-live="polite"></p>
                                                                    </div>
                                                                @elseif ($opt['type'] === 'number')
                                                                    @if ($state['custom'])
                                                                        {{-- Not a number the browser would keep: a numeric input would blank it and lose it on save. --}}
                                                                        <input class="rd-input rd-opt-set" id="{{ $inputId }}" type="text" name="opt[{{ $opt['key'] }}]" value="{{ $val }}" placeholder="Default" @disabled(! $canEdit || $locked)>
                                                                    @else
                                                                        <input class="rd-input @if($val !== '') rd-opt-set @endif" id="{{ $inputId }}" type="number" min="0" name="opt[{{ $opt['key'] }}]" value="{{ $val }}" placeholder="Default" @disabled(! $canEdit || $locked)>
                                                                    @endif
                                                                @elseif (\App\Support\StrategyOptionCatalog::isSensitive((string) $opt['key']))
                                                                    {{-- A stored credential never goes back to the browser: blank keeps it, "Clear" removes it. --}}
                                                                    <input class="rd-input @if($val !== '') rd-opt-set @endif" id="{{ $inputId }}" type="password" autocomplete="new-password" name="opt[{{ $opt['key'] }}]" value="" placeholder="{{ $val !== '' ? 'Stored — leave blank to keep' : 'Default' }}" @disabled(! $canEdit || $locked)>
                                                                    @if ($val !== '')
                                                                        <label class="rd-check"><input type="checkbox" name="clear_secret[]" value="{{ $opt['key'] }}" @disabled(! $canEdit || $locked)><span>Clear the stored value</span></label>
                                                                    @endif
                                                                @else
                                                                    <input class="rd-input @if($val !== '') rd-opt-set @endif" id="{{ $inputId }}" type="text" name="opt[{{ $opt['key'] }}]" value="{{ $val }}" placeholder="Default" @disabled(! $canEdit || $locked)>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </section>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach

                            <div class="rd-strategy-pane" id="strategy-pane-custom" role="tabpanel" aria-labelledby="strategy-tab-custom" data-pane="custom" hidden>
                                @if (! empty($retiredOptions))
                                    <section class="rd-strategy-section">
                                        <header class="rd-strategy-section__header">
                                            <div>
                                                <h3 class="rd-strategy-section__title">Removed upstream</h3>
                                                <p class="rd-strategy-section__help">These keys are no longer defined by the client. They stay in this strategy, unchanged and visible, but are no longer pushed to devices. Tick one to delete it here.</p>
                                            </div>
                                        </header>
                                        <div class="rd-stack rd-stack--sm">
                                            @foreach ($retiredOptions as $retiredKey => $retired)
                                                <div class="rd-stack rd-stack--sm">
                                                    <div class="rd-strategy-custom-row">
                                                        <input class="rd-input rd-mono" id="retired-{{ $retiredKey }}" value="{{ $retiredKey }}" aria-label="Retired option key" readonly disabled>
                                                        <input class="rd-input rd-mono" value="{{ $retired['value'] }}" aria-label="Stored value for {{ $retiredKey }}" readonly disabled>
                                                        @if ($canEdit)
                                                            <label class="rd-check"><input type="checkbox" name="drop_retired[]" value="{{ $retiredKey }}"><span class="visually-hidden">Remove {{ $retiredKey }} from this strategy</span></label>
                                                        @endif
                                                    </div>
                                                    <p class="rd-strategy-section__help">{{ $retired['note'] }}</p>
                                                </div>
                                            @endforeach
                                        </div>
                                    </section>
                                @endif

                                <section class="rd-strategy-section">
                                    <header class="rd-strategy-section__header">
                                        <div>
                                            <h3 class="rd-strategy-section__title">Custom options</h3>
                                            <p class="rd-strategy-section__help">Add any other <code>config_options</code> key supported by the client. Values are pushed verbatim.</p>
                                        </div>
                                    </header>
                                    <div id="optionRows" class="rd-stack rd-stack--sm"></div>
                                    @if ($canEdit)
                                    <div class="rd-actions rd-actions--end">
                                        <button type="button" class="rd-btn rd-btn--ghost" id="addOption"><i class="ri-add-line" aria-hidden="true"></i> Add custom option</button>
                                    </div>
                                    @endif
                                </section>
                            </div>
                        </div>
                    </div>

                    <div class="rd-strategy-savebar">
                        <p class="rd-help">Saving updates the modified timestamp; clients pull changes within one heartbeat.</p>
                        @if ($canEdit)
                        <button type="submit" class="rd-btn rd-btn--primary rd-btn--save" data-state="idle">Save</button>
                        @endif
                    </div>
                </form>
            </div>
        </section>

        <section class="rd-card rd-card--flush" aria-labelledby="strategy-assignments-title">
            <div class="rd-card__header">
                <div>
                    <p class="rd-card__eyebrow">Rollout scope</p>
                    <h2 class="rd-card__title" id="strategy-assignments-title">Assignments</h2>
                </div>
                <span class="rd-badge rd-badge--muted">{{ $strategy->assignments->count() }} {{ Str::plural('target', $strategy->assignments->count()) }}</span>
            </div>

            @if ($canEdit)
            <form method="POST" action="{{ route('admin.strategies.assignments.store', $strategy) }}" class="rd-toolbar rd-strategy-assignment-form">
                @csrf
                <div class="rd-toolbar__group rd-grow">
                    <label class="visually-hidden" for="targetType">Assignment type</label>
                    <select class="rd-select rd-toolbar__control" name="target_type" id="targetType">
                        <option value="device">Device</option>
                        <option value="user">User</option>
                        <option value="device_group">Device Group</option>
                    </select>

                    <div class="rd-combo rd-max-w-lg" data-target="device" data-url="{{ route('admin.devices.search') }}">
                        <input type="hidden" name="target_id">
                        <input type="text" class="rd-input rd-combo__input" aria-label="Device" placeholder="Search device by ID, host, or alias…" autocomplete="off">
                        <div class="rd-combo__menu"></div>
                    </div>
                    <div class="rd-combo rd-max-w-md" data-target="user" data-url="{{ route('admin.users.search') }}" hidden>
                        <input type="hidden" name="target_id" disabled>
                        <input type="text" class="rd-input rd-combo__input" aria-label="User" placeholder="Search user…" autocomplete="off">
                        <div class="rd-combo__menu"></div>
                    </div>
                    <select class="rd-select rd-max-w-md" name="target_id" data-target="device_group" aria-label="Device group" hidden disabled>
                        @foreach ($deviceGroups as $group)
                            <option value="{{ $group->id }}">{{ $group->name }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> Assign</button>
                </div>
            </form>
            @endif

            <div class="rd-table-wrap" role="region" tabindex="0" aria-label="Strategy assignments table">
                <table class="rd-table rd-table--compact">
                    <thead><tr><th>Type</th><th>Target</th><th><span class="visually-hidden">Action</span></th></tr></thead>
                    <tbody>
                    @forelse ($strategy->assignments as $assignment)
                        @php
                            $label = match ($assignment->target_type) {
                                'device' => optional($deviceMap->get($assignment->target_id))->rustdesk_id ?? ('#'.$assignment->target_id),
                                'user' => optional($userMap->get($assignment->target_id))->username ?? ('#'.$assignment->target_id),
                                'device_group' => optional($deviceGroupMap->get($assignment->target_id))->name ?? ('#'.$assignment->target_id),
                                default => '#'.$assignment->target_id,
                            };
                        @endphp
                        <tr>
                            <td><span class="rd-badge rd-badge--muted">{{ $targetLabels[$assignment->target_type] ?? $assignment->target_type }}</span></td>
                            <td class="rd-table__primary">{{ $label }}</td>
                            <td>
                                <div class="rd-table__actions">
                                    @if ($canEdit)
                                    <form method="POST" action="{{ route('admin.strategies.assignments.destroy', $assignment) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-icon-btn rd-icon-btn--danger" aria-label="Remove assignment for {{ $label }}" title="Remove assignment" data-confirm="Remove this assignment?"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                    </form>
                                    @else
                                        <span class="rd-muted">View only</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3">
                                <div class="rd-empty">
                                    <i class="ri-node-tree rd-empty__icon" aria-hidden="true"></i>
                                    <p class="rd-empty__title">No assignments yet</p>
                                    <p class="rd-empty__body">Assign this strategy to a device, user, or device group to begin rollout.</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        var customOptions = {{ \Illuminate\Support\Js::from((object) $customOptions) }};
        var canEdit = @json($canEdit);
        var publicStun = {{ \Illuminate\Support\Js::from(\App\Support\IceServers::PUBLIC_STUN) }};

        // ICE presets fill the text field rather than replacing it with a hidden value: what is
        // saved is what the administrator can read and edit, including a value no preset writes.
        $('[data-ice]').each(function () {
            var $wrap = $(this);
            var $input = $wrap.find('[data-ice-input]');
            var $preset = $wrap.find('[data-ice-preset]');
            var $result = $wrap.find('[data-ice-result]');

            $preset.on('change', function () {
                var preset = String($preset.val());

                if (preset === 'default') {
                    $input.val('').attr('placeholder', 'stun:stun.example.com:3478');
                } else if (preset === 'public-stun') {
                    $input.val(publicStun);
                } else {
                    $input.attr('placeholder', 'turn://user:pass@turn.example.com:3478').trigger('focus');
                }
                $input.trigger('change');
            });

            $wrap.on('click', '[data-ice-probe]', function () {
                var $button = $(this);
                $button.prop('disabled', true);
                $result.text('Asking the configured STUN servers…');

                RD.api({ url: $wrap.data('probe-url'), method: 'POST', json: true, data: {} })
                    .done(function (response) {
                        var lines = [];
                        $.each((response && response.results) || [], function (_, row) {
                            lines.push(row.url + ' — ' + row.status + ' (' + (row.latency_ms === null ? 'n/a' : row.latency_ms + ' ms') + '): ' + row.detail);
                        });
                        if (!lines.length) {
                            lines.push((response && response.message) || 'Nothing was probed.');
                        } else if (response && response.message) {
                            lines.push(response.message);
                        }
                        $result.text(lines.join(' · '));
                        RD.toast(lines[0], 'info');
                    })
                    .fail(function (xhr) {
                        var response = (xhr && xhr.responseJSON) || {};
                        $result.text(response.message || 'The probe could not be started.');
                        RD.toast(response.message || 'The probe could not be started.', 'error');
                    })
                    .always(function () {
                        $button.prop('disabled', false);
                    });
            });
        });

        function optionRow(key, value) {
            var $row = $(
                '<div class="rd-strategy-custom-row">' +
                '<input class="rd-input rd-mono" name="option_keys[]" aria-label="Custom option key" placeholder="Option key">' +
                '<input class="rd-input rd-mono" name="option_values[]" aria-label="Custom option value" placeholder="Value">' +
                '<button type="button" class="rd-icon-btn rd-opt-remove" aria-label="Remove custom option" title="Remove"><i class="ri-close-line" aria-hidden="true"></i></button>' +
                '</div>'
            );
            $row.find('input[name="option_keys[]"]').val(key || '');
            $row.find('input[name="option_values[]"]').val(value == null ? '' : String(value));
            if (!canEdit) {
                $row.find(':input').prop('disabled', true);
                $row.find('.rd-opt-remove').remove();
            }
            return $row;
        }

        var $rows = $('#optionRows');
        Object.keys(customOptions).forEach(function (key) { $rows.append(optionRow(key, customOptions[key])); });

        $('#addOption').on('click', function () {
            $rows.append(optionRow('', ''));
            $('#strategyForm').trigger('change');
            $rows.find('input[name="option_keys[]"]').last().trigger('focus');
        });

        $rows.on('click', '.rd-opt-remove', function () {
            $(this).closest('.rd-strategy-custom-row').remove();
            $('#strategyForm').trigger('change');
        });

        function activateTab($tab, focus) {
            var tab = String($tab.data('tab'));
            $('.rd-strategy-tab').removeClass('is-active').attr('aria-selected', 'false').attr('tabindex', '-1');
            $tab.addClass('is-active').attr('aria-selected', 'true').attr('tabindex', '0');
            $('.rd-strategy-pane').removeClass('is-active').prop('hidden', true)
                .filter('[data-pane="' + tab + '"]').addClass('is-active').prop('hidden', false);
            $('.rd-strategy-toolbar').prop('hidden', tab === 'custom');
            if (focus) { $tab.trigger('focus'); }
        }

        $('.rd-strategy-tab').on('click', function () { activateTab($(this), false); });
        $('.rd-strategy-editor__nav').on('keydown', '.rd-strategy-tab', function (event) {
            var $tabs = $('.rd-strategy-tab');
            var index = $tabs.index(this);
            var next = null;
            if (event.key === 'ArrowDown' || event.key === 'ArrowRight') { next = (index + 1) % $tabs.length; }
            if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') { next = (index - 1 + $tabs.length) % $tabs.length; }
            if (event.key === 'Home') { next = 0; }
            if (event.key === 'End') { next = $tabs.length - 1; }
            if (next !== null) {
                event.preventDefault();
                activateTab($tabs.eq(next), true);
            }
        });

        $('#strategyForm').on('change', 'select[name^="opt["], input[name^="opt["]', function () {
            $(this).toggleClass('rd-opt-set', $(this).val() !== '');
        });

        $('.rd-strategy-toolbar [data-setall]').on('click', function () {
            var mode = String($(this).data('setall'));
            var $pane = $('.rd-strategy-pane.is-active');
            $pane.find('select[name^="opt["]:not(:disabled)').each(function () {
                var $select = $(this);
                if (mode === 'D') { $select.val(''); }
                else if ($select.find('option[value="' + mode + '"]').length) { $select.val(mode); }
                $select.trigger('change');
            });
            if (mode === 'D') {
                $pane.find('input[name^="opt["]:not(:disabled)').each(function () { $(this).val('').trigger('change'); });
            }
            $('#strategyForm').trigger('change');
        });

        function syncTarget() {
            var type = $('#targetType').val();
            $('[data-target]').each(function () {
                var $el = $(this), match = $el.data('target') === type;
                $el.prop('hidden', !match);
                if ($el.is('select')) {
                    $el.prop('disabled', !match);
                } else {
                    var $hidden = $el.find('input[type="hidden"]');
                    $hidden.prop('disabled', !match);
                    if (!match) { $hidden.val(''); $el.find('.rd-combo__input').val(''); }
                }
            });
        }

        $('#targetType').on('change', syncTarget);
        syncTarget();
    });
</script>
@endpush
