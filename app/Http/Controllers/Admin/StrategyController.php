<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Services\AdminScopeService;
use App\Services\ClientConfigService;
use App\Services\DenyListedKeyImpact;
use App\Services\IceProbe;
use App\Support\ClientOptionCatalog;
use App\Support\IceServers;
use App\Support\StrategyEditorTabs;
use App\Support\StrategyOptionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strategy management: list, create, and an editor for the config_options
 * key/value map, enable toggle, and target assignments.
 */
class StrategyController extends Controller
{
    public function __construct(
        private readonly AdminScopeService $scope,
        private readonly DenyListedKeyImpact $impact,
        private readonly IceProbe $iceProbe,
    ) {}

    public function index(Request $request): View
    {
        $strategies = $this->scope->scopeStrategies(
            Strategy::query()->withCount('assignments'),
            $request->user(),
            'strategies.view',
        )->orderBy('name')->paginate(20);

        // How many devices are pinned to each policy on this page. A policy with devices is
        // "in use": deleting it releases them onto the inherited policy, which the row says
        // before someone clicks.
        $deviceCounts = Device::query()
            ->whereIn('strategy_id', $strategies->getCollection()->pluck('id'))
            ->selectRaw('strategy_id, COUNT(*) as c')
            ->groupBy('strategy_id')
            ->pluck('c', 'strategy_id');

        return view('admin.strategies.index', compact('strategies', 'deviceCounts'));
    }

    /**
     * Toggle a strategy as the default fallback. At most one strategy is default at a time;
     * it applies to any device with no device/user/device-group assignment.
     */
    public function setDefault(Request $request, Strategy $strategy): RedirectResponse
    {
        $this->scope->authorizeUnrestricted($request->user(), 'strategies.edit');
        $makeDefault = ! $strategy->is_default;

        Strategy::query()->where('is_default', true)->update(['is_default' => false]);

        if ($makeDefault) {
            $strategy->forceFill(['is_default' => true])->save();
        }

        return redirect()
            ->route('admin.strategies.index')
            ->with('status', $makeDefault ? "“{$strategy->name}” is now the default strategy." : 'Default strategy cleared.');
    }

    public function create(Request $request): View
    {
        $this->scope->authorizeUnrestricted($request->user(), 'strategies.edit');
        $strategy = new Strategy(['enabled' => true, 'options' => []]);

        return view('admin.strategies.create', compact('strategy'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->scope->authorizeUnrestricted($request->user(), 'strategies.edit');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        Strategy::create([
            'name' => $data['name'],
            'note' => $data['note'] ?? null,
            'enabled' => true,
            'options' => [],
            'modified_at' => time(),
        ]);

        return redirect()
            ->route('admin.strategies.index')
            ->with('status', 'Strategy created.');
    }

    public function edit(Request $request, Strategy $strategy): View
    {
        $this->scope->authorizeStrategy($request->user(), (int) $strategy->id, 'strategies.view');
        $strategy->load('assignments');

        // Device groups are few, so the picker stays a plain select; devices and users are
        // chosen with a searchable combobox (so we never load thousands of rows here).
        $scopePermission = $request->user()->hasPermission('strategies.edit')
            ? 'strategies.edit'
            : 'strategies.view';
        $deviceGroups = $this->scope->scopeDeviceGroups(
            DeviceGroup::query(),
            $request->user(),
            $scopePermission,
        )->orderBy('name')->get(['id', 'name']);

        // Readable labels for the EXISTING assignments only — look up just the referenced ids.
        $byType = $strategy->assignments->groupBy('target_type');
        $deviceMap = Device::whereIn('id', ($byType['device'] ?? collect())->pluck('target_id'))
            ->get(['id', 'rustdesk_id'])->keyBy('id');
        $userMap = User::whereIn('id', ($byType['user'] ?? collect())->pluck('target_id'))
            ->get(['id', 'username'])->keyBy('id');
        $deviceGroupMap = $deviceGroups->keyBy('id');

        // The known-option catalog (client-Settings-style tabs → sections → options) plus any
        // options the strategy carries that are NOT in the catalog — those keep the free-form
        // key/value editor. Keys the client no longer defines get their own read-only block so a
        // legacy strategy stays loadable without looking like a supported control.
        // Regrouped by what a push can reach: settings only a custom-built client reads, and
        // settings that live in the user's own files on the device, get their own tabs.
        $tabs = StrategyEditorTabs::arrange((array) config('strategy_options.tabs', []));
        $definitions = StrategyOptionCatalog::definitions();
        $storedOptions = (array) ($strategy->options ?? []);
        $customOptions = array_diff_key($storedOptions, $definitions);

        // A stored value the control cannot express (say `true` for a toggle that only offers
        // Y/N) is rendered as-is under "Custom: …" instead of falling back to "Default": the
        // next save of an unrelated field must not delete a value an administrator stored.
        $optionStates = $this->optionStates($definitions, $storedOptions, (int) $strategy->modified_at);

        // A delegated editor (scoped strategies.edit) sees full-admin-only controls read-only, so a
        // stray click or a section bulk button cannot turn their save into a guard rejection.
        $canSetFullAdminOnly = $this->scope->isUnrestricted($request->user(), 'strategies.edit');

        $retiredDefinitions = (array) config('strategy_options.removed', []);
        $retiredOptions = [];
        foreach ($retiredDefinitions as $key => $definition) {
            if (! array_key_exists($key, (array) ($strategy->options ?? []))) {
                continue;
            }
            $retiredOptions[$key] = $definition + [
                'value' => (string) $strategy->options[$key],
            ];
        }
        $customOptions = array_diff_key($customOptions, $retiredDefinitions);

        // How many devices report a client new enough to ignore each deny-listed key. One grouped
        // query feeds every badge on the page (App\Services\DenyListedKeyImpact).
        $denyListImpact = $this->impact->for($request->user(), 'strategies.view');

        return view('admin.strategies.edit', compact(
            'strategy',
            'deviceGroups',
            'deviceMap',
            'userMap',
            'deviceGroupMap',
            'tabs',
            'optionStates',
            'canSetFullAdminOnly',
            'customOptions',
            'retiredOptions',
            'denyListImpact'
        ));
    }

    /**
     * The strategy's custom-built-client settings as a JSON object, for whoever builds the client.
     *
     * A server push can never apply these (they are read from the client's own built-in
     * configuration), so the editor offers them as a hand-off instead. Values the catalog marks
     * sensitive (for example `default-connect-password`) are left out and listed by key only: a
     * download is easy to forward, and a secret belongs in the build pipeline's own secret store.
     */
    public function exportCustomClient(Request $request, Strategy $strategy): Response
    {
        $this->scope->authorizeStrategy($request->user(), (int) $strategy->id, 'strategies.view');

        $settings = [];
        $withheld = [];
        foreach ((array) ($strategy->options ?? []) as $key => $value) {
            $key = (string) $key;
            if (StrategyEditorTabs::bucketFor($key) !== StrategyEditorTabs::CUSTOM_CLIENT) {
                continue;
            }
            if ((bool) (ClientOptionCatalog::get($key)['sensitive'] ?? false)) {
                $withheld[] = $key;

                continue;
            }
            $settings[$key] = (string) $value;
        }
        ksort($settings);
        sort($withheld);

        $body = json_encode([
            'strategy' => (string) $strategy->name,
            'note' => 'Settings a custom-built RustDesk client reads from its own built-in configuration. Public RustDesk releases ignore them and a server cannot push them.',
            'settings' => (object) $settings,
            'withheld_sensitive_keys' => $withheld,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $filename = 'custom-client-settings-strategy-'.(int) $strategy->id.'.json';

        return response($body."\n", 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function update(Request $request, Strategy $strategy): JsonResponse
    {
        $this->scope->authorizeStrategy($request->user(), (int) $strategy->id, 'strategies.edit');
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:255'],
            'enabled' => ['nullable', 'boolean'],
            'opt' => ['nullable', 'array'],
            'opt.*' => ['nullable', 'string', static function (string $attribute, mixed $value, $fail): void {
                if (ClientConfigService::containsControlCharacters((string) $value)) {
                    $fail('Strategy option values must be a single line without control characters.');
                }
            }],
            'option_keys' => ['nullable', 'array'],
            'option_keys.*' => ['nullable', 'string', 'max:255', static function (string $attribute, mixed $value, $fail): void {
                if ((string) $value !== '' && ! ClientConfigService::isValidOptionKey(trim((string) $value))) {
                    $fail('Option keys may contain only letters, numbers, periods, underscores, and hyphens.');
                }
            }],
            'option_values' => ['nullable', 'array'],
            'option_values.*' => ['nullable', 'string', static function (string $attribute, mixed $value, $fail): void {
                if (ClientConfigService::containsControlCharacters((string) $value)) {
                    $fail('Strategy option values must be a single line without control characters.');
                }
            }],
            'drop_retired' => ['nullable', 'array'],
            'drop_retired.*' => ['nullable', 'string', 'max:255'],
            'clear_secret' => ['nullable', 'array'],
            'clear_secret.*' => ['nullable', 'string', 'max:255'],
        ]);

        foreach (array_keys((array) $request->input('opt', [])) as $key) {
            if (! ClientConfigService::isValidOptionKey((string) $key)) {
                throw ValidationException::withMessages([
                    'opt' => 'Strategy option keys may contain only letters, numbers, periods, underscores, and hyphens.',
                ]);
            }
        }

        $options = [];
        $definitions = StrategyOptionCatalog::definitions();

        /** @var array<array-key, mixed> $storedOptions */
        $storedOptions = (array) ($strategy->options ?? []);

        // Known catalog options post as opt[<key>]=<value>; an empty value means "leave the
        // client's own default" (option2bool treats "" as the per-key default), so it's omitted.
        // A credential field is rendered empty (its value never goes back to the browser), so for
        // those an empty value keeps the stored one unless "Clear the stored value" was ticked.
        $clearSecrets = array_map(strval(...), (array) $request->input('clear_secret', []));
        foreach ((array) $request->input('opt', []) as $key => $val) {
            $key = trim((string) $key);
            $val = (string) $val;
            if ($key === '') {
                continue;
            }
            if ($val === '' && StrategyOptionCatalog::isSensitive($key) && ! in_array($key, $clearSecrets, true)) {
                $stored = (string) ($storedOptions[$key] ?? '');
                if ($stored !== '') {
                    $options[$key] = $stored;
                }

                continue;
            }
            if ($val === '') {
                continue;
            }
            $options[$key] = $val;
        }

        // Custom (non-catalog) options: parallel key/value rows; skip empty keys. A row that
        // names a built-in control (or repeats a posted opt[] key) still wins — a value an
        // administrator stored always wins — but the response says so instead of leaving the
        // admin to guess which of the two applied.
        $keys = $request->input('option_keys', []);
        $values = $request->input('option_values', []);
        $builtInOverrides = [];
        foreach ($keys as $i => $key) {
            $key = trim((string) $key);
            if ($key === '') {
                continue;
            }
            if (isset($definitions[$key]) || array_key_exists($key, $options)) {
                $builtInOverrides[] = $key;
            }
            $options[$key] = (string) ($values[$i] ?? '');
        }

        // A catalog value the control cannot express is kept when the request never mentions its
        // key: the form could not have offered it, so silence is not an administrator clearing it.
        // (An explicit empty opt[] value is the editor's "Default" choice and still clears the
        // key, and a delegated editor's attempt to change a protected one is still rejected.)
        $postedOpt = (array) $request->input('opt', []);
        foreach ($storedOptions as $storedKey => $storedValue) {
            $storedKey = (string) $storedKey;
            $storedValue = (string) $storedValue;
            if ($storedValue === '' || ! isset($definitions[$storedKey])) {
                continue;
            }
            if (array_key_exists($storedKey, $options) || array_key_exists($storedKey, $postedOpt)) {
                continue;
            }
            if (! StrategyOptionCatalog::acceptsValue($definitions[$storedKey], $storedValue)) {
                $options[$storedKey] = $storedValue;
            }
        }

        // Keys the client no longer defines are preserved exactly as stored (the editor shows
        // them read-only) until an admin ticks them for removal. Only retired keys qualify, so
        // this path cannot be used to inject an arbitrary option.
        $retiredKeys = array_keys((array) config('strategy_options.removed', []));
        $droppedKeys = array_map(strval(...), (array) $request->input('drop_retired', []));
        foreach ($storedOptions as $storedKey => $storedValue) {
            $storedKey = (string) $storedKey;
            if (in_array($storedKey, $retiredKeys, true) && ! in_array($storedKey, $droppedKeys, true)) {
                $options[$storedKey] = (string) $storedValue;
            }
        }

        // The editor renders full-admin-only catalog controls disabled for a delegated editor, so
        // the browser posts nothing for them: carry the stored value through instead of reading
        // that silence as "Default". Only catalog keys absent from both opt[] and the custom rows
        // qualify. Free-form custom rows stay editable, so dropping a protected one there is still
        // a removal, and the guard below still rejects any attempt to set, change or clear one.
        if (! $this->scope->isUnrestricted($request->user(), 'strategies.edit')) {
            foreach ($storedOptions as $storedKey => $storedValue) {
                $storedKey = (string) $storedKey;
                if (isset($definitions[$storedKey])
                    && in_array(strtolower($storedKey), ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS, true)
                    && ! array_key_exists($storedKey, $options)
                    && ! array_key_exists($storedKey, $postedOpt)) {
                    $options[$storedKey] = (string) $storedValue;
                }
            }
        }

        $this->guardFullAdminOnlyOptions($request, (array) ($strategy->options ?? []), $options);

        // ICE servers are a typed list the client parses strictly: an unknown scheme is dropped
        // and a TURN entry without credentials fails every peer connection. Refuse a *changed*
        // value the client could not use, before anything is written. A value that was already
        // stored and was not edited here stays untouched (the editor shows it verbatim) so an
        // unrelated save is never blocked by a legacy entry.
        $iceWarnings = $this->validateIceServers($options, $storedOptions);

        $strategy->fill([
            'name' => $request->input('name'),
            'note' => $request->input('note'),
            'enabled' => $request->boolean('enabled'),
            'options' => $options,
            // Bump so clients pull the new config within one heartbeat.
            'modified_at' => time(),
        ])->save();

        $warnings = [];

        if ($iceWarnings !== []) {
            $warnings[] = implode(' ', $iceWarnings);
        }

        // A custom row that duplicates a built-in control kept its own value; say so, because
        // otherwise the admin sees two places claiming to set the same key.
        $builtInOverrideWarning = ClientConfigService::customOverridesBuiltInWarning($builtInOverrides);
        if ($builtInOverrideWarning !== null) {
            $warnings[] = $builtInOverrideWarning;
        }

        // Catalog entries carry the client-ignored warning inline; only free-form keys need it
        // here, so an admin who pastes a deny-listed key is told instead of silently pushing
        // nothing.
        $customIgnored = array_diff(array_keys($options), array_keys($definitions));
        $ignoredWarning = ClientConfigService::strategyIgnoredWarning($customIgnored);
        if ($ignoredWarning !== null) {
            $warnings[] = $ignoredWarning;
        }

        return response()->json($warnings === [] ? (object) [] : ['warning' => implode(' ', $warnings)]);
    }

    /**
     * Check a *changed* `ice-servers` value and return advisory warnings.
     *
     * An invalid list is refused rather than stored: the client drops entries it cannot parse,
     * and one TURN entry without credentials makes every peer connection fail, which is a
     * failure mode nothing in the console would explain later. A stored value that was not
     * edited here is left exactly as it is.
     *
     * @param  array<string, string>  $options  The options about to be saved.
     * @param  array<array-key, mixed>  $storedOptions  What the strategy held before.
     * @return list<string>
     */
    private function validateIceServers(array $options, array $storedOptions): array
    {
        if (! array_key_exists('ice-servers', $options)) {
            return [];
        }

        $value = (string) $options['ice-servers'];
        $previous = (string) ($storedOptions['ice-servers'] ?? '');

        if ($value === $previous) {
            return [];
        }

        $parsed = IceServers::parse($value);

        if ($parsed['errors'] !== []) {
            throw ValidationException::withMessages([
                'opt.ice-servers' => 'ICE servers: '.implode(' ', $parsed['errors']),
            ]);
        }

        return $parsed['warnings'];
    }

    /**
     * Ask each STUN server in this strategy's stored `ice-servers` value for a binding response.
     *
     * The host list comes from the strategy, never from the request: an operator can only probe
     * a server they already configured, which is what keeps this from becoming an outbound
     * request forwarder. Rate limiting lives on the route, so a stuck button cannot hammer a
     * third party.
     */
    public function probeIce(Request $request, Strategy $strategy): JsonResponse
    {
        $this->scope->authorizeStrategy($request->user(), (int) $strategy->id, 'strategies.edit');

        $value = (string) ($strategy->pushableOptions()['ice-servers'] ?? '');
        $entries = IceServers::stunEntries($value);

        if ($entries === []) {
            return response()->json([
                'results' => [],
                'message' => 'No STUN server is configured for this policy, so there is nothing to probe. '
                    .'TURN servers are not probed (an Allocate request needs the credential handshake).',
            ]);
        }

        return response()->json([
            'results' => $this->iceProbe->probeAll($entries),
            'message' => count($entries) > IceProbe::MAX_ENTRIES
                ? 'Probed the first '.IceProbe::MAX_ENTRIES.' STUN servers only.'
                : 'TURN servers are not probed.',
        ]);
    }

    public function storeAssignment(Request $request, Strategy $strategy): RedirectResponse
    {
        $this->scope->authorizeStrategy($request->user(), (int) $strategy->id, 'strategies.edit');
        $data = $request->validate([
            'target_type' => ['required', Rule::in([
                StrategyAssignment::TARGET_DEVICE,
                StrategyAssignment::TARGET_USER,
                StrategyAssignment::TARGET_DEVICE_GROUP,
            ])],
            'target_id' => ['required', 'integer'],
        ]);

        if ($data['target_type'] === StrategyAssignment::TARGET_DEVICE) {
            $this->scope->authorizeDevice(
                $request->user(),
                Device::findOrFail($data['target_id']),
                'strategies.edit',
            );
        } elseif ($data['target_type'] === StrategyAssignment::TARGET_USER) {
            $this->scope->authorizeUser(
                $request->user(),
                User::findOrFail($data['target_id']),
                'strategies.edit',
            );
        } else {
            DeviceGroup::findOrFail($data['target_id']);
            $this->scope->authorizeDeviceGroup(
                $request->user(),
                (int) $data['target_id'],
                'strategies.edit',
            );
        }

        $strategy->assignments()->firstOrCreate([
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
        ]);

        $strategy->forceFill(['modified_at' => time()])->save();

        return redirect()
            ->route('admin.strategies.edit', $strategy)
            ->with('status', 'Assignment added.');
    }

    public function destroyAssignment(Request $request, StrategyAssignment $assignment): RedirectResponse
    {
        $strategyId = $assignment->strategy_id;
        $this->scope->authorizeStrategy($request->user(), (int) $strategyId, 'strategies.edit');
        $assignment->delete();

        Strategy::whereKey($strategyId)->update(['modified_at' => time()]);

        return redirect()
            ->route('admin.strategies.edit', $strategyId)
            ->with('status', 'Assignment removed.');
    }

    public function destroy(Request $request, Strategy $strategy): RedirectResponse
    {
        $this->scope->authorizeStrategy($request->user(), (int) $strategy->id, 'strategies.edit');

        // `devices.strategy_id` points at this row without a foreign key: a device left holding
        // the id of a deleted policy would keep a policy that no longer exists and would never
        // receive the default one. Clearing it puts the device back on the inherited policy,
        // which is what the dialog says.
        $released = DB::transaction(function () use ($strategy): int {
            $released = Device::query()->where('strategy_id', $strategy->id)->update(['strategy_id' => null]);
            $strategy->assignments()->delete();
            $strategy->delete();

            return $released;
        });

        $suffix = $released === 1
            ? '1 device now inherits its policy.'
            : "{$released} devices now inherit their policy.";

        return redirect()
            ->route('admin.strategies.index')
            ->with('status', 'Device policy deleted. '.$suffix);
    }

    /**
     * Per-option editor state: which stored values the control cannot express (they render as
     * "Custom: …" and are preserved verbatim), whether the client reads only an exact `Y` as on,
     * and the one-time notice for a key that became a built-in control after this strategy was
     * last saved.
     *
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<array-key, mixed>  $stored
     * @return array<string, array{custom: bool, only_y_means_on: bool, kept_notice: ?string}>
     */
    private function optionStates(array $definitions, array $stored, int $modifiedAt): array
    {
        $states = [];

        foreach ($definitions as $key => $definition) {
            $value = (string) ($stored[$key] ?? '');
            $states[$key] = [
                'custom' => $value !== '' && ! StrategyOptionCatalog::acceptsValue($definition, $value),
                'only_y_means_on' => StrategyOptionCatalog::onlyYMeansOn($key),
                'kept_notice' => $value === '' ? null : $this->keptValueNotice($definition, $value, $modifiedAt),
            ];
        }

        return $states;
    }

    /**
     * The notice for a key this strategy already carried before the catalog offered a control
     * for it (`added_in` / `added_on` in config/strategy_options.php). It disappears on its own
     * once the strategy is saved again, because that bumps `modified_at`.
     *
     * @param  array<string, mixed>  $definition
     */
    private function keptValueNotice(array $definition, string $value, int $modifiedAt): ?string
    {
        $addedIn = $definition['added_in'] ?? null;
        $addedOn = $definition['added_on'] ?? null;
        if (! is_string($addedIn) || ! is_string($addedOn)) {
            return null;
        }

        $addedAt = strtotime($addedOn.' 00:00:00 UTC');
        if ($addedAt === false || $modifiedAt >= $addedAt) {
            return null;
        }

        // A credential is never echoed back, not even inside a notice.
        $shown = StrategyOptionCatalog::isSensitive((string) ($definition['key'] ?? '')) ? 'a value' : "`{$value}`";

        return "Added as a built-in control in RD-API {$addedIn}. This strategy already had "
            ."{$shown} set by hand; it was kept and is still pushed.";
    }

    /**
     * Server-redirect and proxy-credential options are full-administrator territory: a delegated
     * editor may keep them exactly as stored but not add, change or remove them.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    private function guardFullAdminOnlyOptions(Request $request, array $before, array $after): void
    {
        if ($this->scope->isUnrestricted($request->user(), 'strategies.edit')) {
            return;
        }

        $changed = ClientConfigService::changedFullAdminOnlyKeys($before, $after);
        if ($changed !== []) {
            throw ValidationException::withMessages([
                'opt' => 'Only a full administrator can set or change: '.implode(', ', $changed).'.',
            ]);
        }
    }
}
