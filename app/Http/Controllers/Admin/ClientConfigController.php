<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Strategy;
use App\Services\AdminScopeService;
use App\Services\ClientConfigBuilder;
use App\Services\ClientConfigService;
use App\Services\ServerKeyService;
use App\Support\ClientOptionCatalog;
use App\Support\ClientVersion;
use App\Support\RustDeskTomlOptions;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * "Client Config" generator: produces the RustDesk server-config string, the mobile QR code,
 * and the renamed-installer filename so admins can roll out pre-configured clients without
 * editing each one by hand (the open-source equivalent of Pro's client generator).
 *
 * `options()` is the read-only companion page: every option the client defines, and the route
 * that can actually apply it (docs/modernization/18-client-option-apply-routes.md).
 */
class ClientConfigController extends Controller
{
    /**
     * Human words for the derived apply routes, in the order a builder should offer them.
     *
     * @var array<string, string>
     */
    private const ROUTE_LABELS = [
        ClientOptionCatalog::ROUTE_STRATEGY => 'Strategy',
        ClientOptionCatalog::ROUTE_OPTION_CLI => '--option',
        ClientOptionCatalog::ROUTE_LOCAL_TOML => 'RustDesk_local.toml',
        ClientOptionCatalog::ROUTE_DEFAULT_TOML => 'RustDesk_default.toml',
        ClientOptionCatalog::ROUTE_CUSTOM_CLIENT => 'Custom-built client only',
    ];

    /** Human words for the client key list a key lives in. */
    private const TIER_LABELS = [
        'settings' => 'Settings',
        'local' => 'Local',
        'display' => 'Display',
        'builtin' => 'Built-in',
        'other' => 'Not in 1.5.5',
    ];

    /**
     * The tiers a builder can emit a command or a file for. A built-in key only a signed custom
     * client can carry, and an "other" key has no route at all, so neither may be included.
     *
     * @var list<string>
     */
    private const SETTABLE_TIERS = ['settings', 'local', 'display'];

    /**
     * The files an administrator may paste for the compare step, by the tier whose keys each one
     * holds. RustDesk.toml is deliberately absent: it carries the device ID, the password and the
     * key pair (docs/modernization/18-client-option-apply-routes.md §3).
     *
     * @var list<string>
     */
    private const COMPARABLE_TIERS = ['settings', 'local', 'display'];

    public function __construct(private readonly AdminScopeService $scope) {}

    public function index(Request $request, ClientConfigService $config): Response
    {
        // Keep non-sensitive GET deep links working, but deliberately ignore unlock_pin even
        // when a legacy/bookmarked URL includes it. Sensitive output is generated only by POST.
        return $this->renderPage($request, $config, $request->only([
            'host', 'relay', 'api', 'key', 'strategy',
        ]));
    }

    /**
     * The catalog page and the builder form: every client option RustDesk 1.5.5 defines, the
     * apply routes that can reach it, and — on the POST companion — a control per settable key.
     * Nothing is read from a strategy here, so no stored value — and no secret — can reach this
     * page. The only inputs are optional GET filter parameters, which merely pre-select the
     * filter controls: filtering runs in the page, so the whole table is server-rendered and
     * stays complete without JavaScript.
     */
    public function options(Request $request): View
    {
        return view('admin.client_config.options', $this->optionViewData(
            $request,
            $this->selectionFromOldInput(),
            null,
        ));
    }

    /**
     * Build the commands and file edits for a hand-picked selection of options. Values are read
     * from the POST body only (never a query string, where they would enter browser and proxy
     * logs), never logged, and never flashed to the session for a sensitive key. The response
     * carries no-store headers because its output can contain a secret.
     *
     * The optional compare step reads one pasted client config file to say what the output
     * below would change in it. The paste is parsed in this request only: it is never stored,
     * never logged, never flashed back, and only the diffed values of non-secret keys reach the
     * page.
     */
    public function build(Request $request, ClientConfigBuilder $builder): Response|RedirectResponse
    {
        $payload = $request->request->all();
        $canSetFullAdminOnly = $this->scope->isUnrestricted($request->user(), 'deploy.view');
        $included = $this->requestedIncludeKeys($payload, $canSetFullAdminOnly);

        // Empty textareas arrive as null (ConvertEmptyStringsToNull), so a paste is a string here.
        $currentConfig = is_string($payload['current_config'] ?? null) ? $payload['current_config'] : '';
        $compareTier = is_string($payload['current_config_file'] ?? null) ? $payload['current_config_file'] : '';

        $rules = [
            'include' => ['nullable', 'array', 'max:200'],
            'include.*' => [
                'string',
                'distinct',
                function (string $attribute, mixed $value, Closure $fail) use ($canSetFullAdminOnly): void {
                    $key = is_string($value) ? $value : '';
                    $option = ClientOptionCatalog::get($key);
                    if ($option === null || ! in_array((string) ($option['tier'] ?? ''), self::SETTABLE_TIERS, true)) {
                        // The raw value is a request string: never repeat it in a message.
                        $fail('Only a client option the builder can emit may be included.');

                        return;
                    }
                    if (! $canSetFullAdminOnly && in_array($key, ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS, true)) {
                        $fail('Only a full administrator can set '.$key.'.');
                    }
                },
            ],
            'values' => ['nullable', 'array'],
            'current_config_file' => ['nullable', 'string', Rule::in(self::COMPARABLE_TIERS)],
            'current_config' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, Closure $fail) use ($compareTier): void {
                    // The parser's own message states the rule and repeats nothing it read.
                    $problem = RustDeskTomlOptions::problem(is_string($value) ? $value : '');
                    if ($problem !== null) {
                        $fail($problem);

                        return;
                    }
                    if (! in_array($compareTier, self::COMPARABLE_TIERS, true)) {
                        $fail('Choose which file you pasted, so the comparison knows where its keys live.');
                    }
                },
            ],
        ];

        $messages = [
            'current_config_file.in' => 'Choose RustDesk2.toml, RustDesk_local.toml or RustDesk_default.toml.',
        ];
        foreach ($included as $key) {
            $option = ClientOptionCatalog::get($key) ?? [];
            $rules['values.'.$key] = $this->valueRules($option);
            $messages += $this->valueMessages('values.'.$key, (string) ($option['value'] ?? 'text'));
        }

        $validator = Validator::make($payload, $rules, $messages);

        if ($validator->fails()) {
            $response = redirect()
                ->route('admin.client-config.options')
                ->withErrors($validator)
                // Only known keys and one-line non-secret values are restored: a rejected
                // submission must not put an unrecognised string, or a secret, back in the page.
                ->withInput($this->safeInput($payload, $included));

            $this->applyNoStoreHeaders($response);

            return $response;
        }

        $validated = $validator->validated();
        $values = [];
        foreach ($included as $key) {
            $values[$key] = (string) ($validated['values'][$key] ?? '');
        }

        // A secret only reaches the output when a value was actually given for a key the
        // catalog marks as sensitive.
        $hasSensitive = false;
        foreach ($values as $key => $value) {
            if ($value !== '' && (bool) ((ClientOptionCatalog::get($key) ?? [])['sensitive'] ?? false)) {
                $hasSensitive = true;
            }
        }

        $selection = [];
        foreach ($values as $key => $value) {
            // A secret is never echoed back into an input, so its field comes back empty.
            $selection[$key] = (bool) ((ClientOptionCatalog::get($key) ?? [])['sensitive'] ?? false) ? '' : $value;
        }

        // The paste is parsed here and dropped with the request: nothing is stored or logged.
        $comparison = null;
        if ($currentConfig !== '') {
            $parsed = RustDeskTomlOptions::parse($currentConfig);
            $comparison = $builder->compare($values, $compareTier, $parsed['options'], $parsed['unparsed']);
        }

        $response = response()->view('admin.client_config.options', $this->optionViewData(
            $request,
            ['include' => $included, 'values' => $selection],
            $builder->build($values, $hasSensitive),
            $comparison,
        ));
        $this->applyNoStoreHeaders($response);

        return $response;
    }

    public function generate(Request $request, ClientConfigService $config): Response|RedirectResponse
    {
        // Read generation inputs strictly from the POST body. In particular, never accept an
        // unlock PIN supplied in the query string, where it would enter browser/proxy logs.
        $payload = $request->request->all();
        $validator = Validator::make($payload, [
            'host' => ['nullable', 'string', 'max:255'],
            'relay' => ['nullable', 'string', 'max:255'],
            'api' => ['nullable', 'string', 'max:2048'],
            'key' => ['nullable', 'string', 'max:4096'],
            'strategy' => ['nullable', 'integer', 'exists:strategies,id'],
            'unlock_pin' => [
                'nullable',
                'string',
                'min:'.ClientConfigService::UNLOCK_PIN_MIN_LENGTH,
                'max:'.ClientConfigService::UNLOCK_PIN_MAX_LENGTH,
                'regex:/\A[A-Za-z0-9._~-]+\z/D',
            ],
        ], [
            'unlock_pin.regex' => 'The unlock PIN may contain only letters, numbers, periods, underscores, tildes, and hyphens.',
        ]);

        if ($validator->fails()) {
            // Never flash the PIN to the session on a validation redirect.
            $response = redirect()
                ->route('admin.client-config.index')
                ->withErrors($validator)
                ->withInput(Arr::only($payload, ['host', 'relay', 'api', 'key', 'strategy']));

            $this->applyNoStoreHeaders($response);

            return $response;
        }

        return $this->renderPage($request, $config, $validator->validated());
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function renderPage(Request $request, ClientConfigService $config, array $input): Response
    {
        // Auto-fill from the server's own configured values (env / mounted key file); the
        // admin can still override per-generation via the form.
        $defaults = $this->serverDefaults($request);
        $host = trim((string) ($input['host'] ?? $defaults['host']));
        $relay = trim((string) ($input['relay'] ?? $defaults['relay']));
        $api = trim((string) ($input['api'] ?? $defaults['api']));
        $key = trim((string) ($input['key'] ?? $defaults['key']));
        $unlockPin = trim((string) ($input['unlock_pin'] ?? ''));

        $configString = $installer = $qrSvg = null;
        $installerProblems = [];
        if ($host !== '' || $key !== '') {
            $configString = $config->configString($host, $relay, $api, $key);
            $qrSvg = $config->qrSvg($config->qrPayload($host, $relay, $api, $key));
            // A renamed installer is a file name: values Windows cannot store in one (a base64
            // key with '/', any API URL, a host with a port) are reported instead of silently
            // dropped, because a truncated key would break server authentication.
            $installerProblems = $config->installerFilenameProblems($host, $relay, $key);
            if ($installerProblems === []) {
                $installer = $config->installerFilename($host, $relay, $api, $key);
            }
        }

        // Optional: turn a Strategy's options into a paste-ready install script
        // (`rustdesk --option <key> <value>` per option, + the unlock PIN when set).
        $strategies = $this->scope->scopeStrategies(
            Strategy::query(),
            $request->user(),
            'deploy.view',
        )->orderBy('name')->get(['id', 'name']);
        $strategyId = (int) ($input['strategy'] ?? 0);
        $selectedStrategy = null;
        if ($strategyId > 0) {
            $selectedStrategy = Strategy::find($strategyId);
            if ($selectedStrategy !== null) {
                $this->scope->authorizeStrategy($request->user(), $strategyId, 'deploy.view');
            }
        }
        $installScript = null;
        $pinCommands = null;
        $scriptWarning = null;

        try {
            if ($selectedStrategy) {
                $installScript = $config->installScript($selectedStrategy->pushableOptions(), $unlockPin);
            }
            if ($unlockPin !== '') {
                // The standalone PIN card consumes the same safely quoted service output.
                $pinCommands = $config->installScript([], $unlockPin);
            }
        } catch (InvalidArgumentException) {
            // Legacy data may predate the key/value validation. Refuse to render executable
            // output and direct the admin to repair the strategy instead of emitting it.
            $installScript = null;
            $pinCommands = null;
            $scriptWarning = 'The selected strategy contains an option that cannot be rendered safely. Edit the strategy and remove unsupported keys or control characters.';
        }

        $response = response()->view('admin.client_config.index', [
            'host' => $host,
            'relay' => $relay,
            'api' => $api,
            'key' => $key,
            'configString' => $configString,
            'installer' => $installer,
            'installerProblems' => $installerProblems,
            'qrSvg' => $qrSvg,
            'unlockPin' => $unlockPin,
            'strategies' => $strategies,
            'strategyId' => $strategyId,
            'selectedStrategy' => $selectedStrategy,
            'installScript' => $installScript,
            'pinCommands' => $pinCommands,
            'scriptWarning' => $scriptWarning,
            // The supported client floor belongs on the page that hands out installers: an
            // operator packaging an old client is how a fleet ends up below it.
            'minClientVersion' => ClientVersion::floor(),
        ]);
        $this->applyNoStoreHeaders($response);

        return $response;
    }

    private function applyNoStoreHeaders(Response|RedirectResponse $response): void
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        $response->headers->set('Referrer-Policy', 'no-referrer');
    }

    /**
     * Every catalog key with the routes derived for it, sorted by tier (the order the client reads
     * its config layers) and then by key. The builder-only fields (`default`, `default_note`,
     * `example`, `source`) are optional in the catalog, so a row simply carries null when its key
     * does not define them.
     *
     * @return list<array<string, mixed>>
     */
    private function optionRows(): array
    {
        $tiers = ClientOptionCatalog::tiers();

        return collect(ClientOptionCatalog::all())
            ->map(function (array $option, string $key) use ($tiers): array {
                $tier = (string) ($option['tier'] ?? '');
                $rank = array_search($tier, $tiers, true);

                return [
                    'key' => $key,
                    'label' => (string) ($option['label'] ?? $key),
                    'tier' => $tier,
                    'tier_rank' => $rank === false ? count($tiers) : $rank,
                    'routes' => ClientOptionCatalog::routes($key),
                    'sensitive' => (bool) ($option['sensitive'] ?? false),
                    'deny_listed_since' => $option['deny_listed_since'] ?? null,
                    'note' => $option['note'] ?? null,
                    'source' => $this->rowText($option['source'] ?? null),
                    'value' => (string) ($option['value'] ?? 'text'),
                    'choices' => $this->rowChoices($option),
                    'default' => $this->rowText($option['default'] ?? null),
                    'default_note' => $this->rowText($option['default_note'] ?? null),
                    'example' => $this->rowText($option['example'] ?? null),
                    'settable' => in_array($tier, self::SETTABLE_TIERS, true),
                    'full_admin_only' => in_array($key, ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS, true),
                ];
            })
            ->sortBy([['tier_rank', 'asc'], ['key', 'asc']])
            ->values()
            ->all();
    }

    /**
     * A catalog value the form may show: a non-empty scalar, or nothing. An array (or anything
     * else a future catalog field might hold) is never cast into "Array" inside a control, and an
     * empty string is the same as an absent field.
     */
    private function rowText(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    /**
     * The offered values for a choice option, with an explicit empty entry so "remove the key" is
     * always selectable.
     *
     * @param  array<string, mixed>  $option
     * @return array<string, string>
     */
    private function rowChoices(array $option): array
    {
        $choices = [];
        foreach ((array) ($option['choices'] ?? []) as $value => $label) {
            $choices[(string) $value] = is_string($label) || is_int($label) || is_float($label) ? (string) $label : (string) $value;
        }

        if (! array_key_exists('', $choices)) {
            $choices = ['' => 'Remove the key'] + $choices;
        }

        return $choices;
    }

    /**
     * The whole page: the catalog table, the filters, the builder form controls and — after a
     * POST — the generated output and, when a file was pasted, what it would change there.
     *
     * @param  array{include: list<string>, values: array<string, string>}  $selection
     * @param  array<string, mixed>|null  $output
     * @param  array<string, mixed>|null  $comparison
     * @return array<string, mixed>
     */
    private function optionViewData(Request $request, array $selection, ?array $output, ?array $comparison = null): array
    {
        $tiers = ClientOptionCatalog::tiers();
        $tierParam = $request->query('tier');
        $routeParam = $request->query('route');

        $filters = [
            'q' => mb_substr(trim(is_string($request->query('q')) ? $request->query('q') : ''), 0, 100),
            'tier' => is_string($tierParam) && in_array($tierParam, $tiers, true) ? $tierParam : '',
            'route' => is_string($routeParam) && array_key_exists($routeParam, self::ROUTE_LABELS) ? $routeParam : '',
            'deny' => $request->boolean('deny'),
        ];

        return [
            'rows' => $this->optionRows(),
            'filters' => $filters,
            'routeLabels' => self::ROUTE_LABELS,
            'tierLabels' => self::TIER_LABELS,
            'compareFiles' => self::COMPARABLE_TIERS,
            'selection' => $selection,
            'output' => $output,
            'comparison' => $comparison,
            'canSetFullAdminOnly' => $this->scope->isUnrestricted($request->user(), 'deploy.view'),
        ];
    }

    /**
     * The selection a rejected POST flashed back, filtered again on the way out: the form only
     * ever shows catalog keys, and never a secret.
     *
     * @return array{include: list<string>, values: array<string, string>}
     */
    private function selectionFromOldInput(): array
    {
        $include = [];
        foreach ((array) old('include', []) as $key) {
            if (is_string($key) && ! in_array($key, $include, true) && ClientOptionCatalog::get($key) !== null) {
                $include[] = $key;
            }
        }

        $values = [];
        foreach ((array) old('values', []) as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                continue;
            }
            $option = ClientOptionCatalog::get($key);
            if ($option === null || (bool) ($option['sensitive'] ?? false)) {
                continue;
            }
            $values[$key] = $value;
        }

        return ['include' => $include, 'values' => $values];
    }

    /**
     * The catalog keys this request may include, read from the raw body: the tiers a builder can
     * emit, and a full-admin-only key only for an administrator allowed to set it. Anything else
     * is dropped here, so it can never be echoed back into the page.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function requestedIncludeKeys(array $payload, bool $canSetFullAdminOnly): array
    {
        $requested = $payload['include'] ?? [];
        if (! is_array($requested)) {
            return [];
        }

        $keys = [];
        foreach ($requested as $value) {
            if (! is_string($value) || in_array($value, $keys, true)) {
                continue;
            }
            $option = ClientOptionCatalog::get($value);
            if ($option === null || ! in_array((string) ($option['tier'] ?? ''), self::SETTABLE_TIERS, true)) {
                continue;
            }
            if (! $canSetFullAdminOnly && in_array($value, ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS, true)) {
                continue;
            }
            $keys[] = $value;
        }

        return $keys;
    }

    /**
     * The validation rules for one included key's value, per the catalog's own `value` type. An
     * empty value is always allowed and means "remove the key so the client falls back to its
     * default".
     *
     * @param  array<string, mixed>  $option
     * @return list<mixed>
     */
    private function valueRules(array $option): array
    {
        return match ((string) ($option['value'] ?? 'text')) {
            'bool' => ['nullable', 'string', Rule::in(['Y', 'N', ''])],
            'choice' => ['nullable', 'string', Rule::in(array_keys($this->rowChoices($option)))],
            'number' => ['nullable', 'string', 'regex:/\A(0|[1-9]\d*)(\.\d+)?\z/D'],
            default => [
                'nullable',
                'string',
                'max:1024',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (ClientConfigService::containsControlCharacters((string) $value)) {
                        $fail('A value must be a single line without control characters.');
                    }
                },
            ],
        };
    }

    /**
     * Messages for one key's value rules, keyed by the exact attribute so an operator hears what
     * the control accepts instead of the raw `values.<key>` field name.
     *
     * @return array<string, string>
     */
    private function valueMessages(string $attribute, string $type): array
    {
        return match ($type) {
            'bool' => [$attribute.'.in' => 'Choose Y or N, or leave the field on "Not set" to remove the key.'],
            'choice' => [$attribute.'.in' => 'Choose one of the offered values, or leave the field on "Not set" to remove the key.'],
            'number' => [$attribute.'.regex' => 'Enter a number (digits, optionally with a decimal point), or leave the field empty to remove the key.'],
            default => [$attribute.'.max' => 'A value may be at most 1024 characters long.'],
        };
    }

    /**
     * The part of a rejected submission the form may show again: catalog keys this request was
     * allowed to include, one-line values only, and never a secret. The pasted client config is
     * deliberately absent — only the file it was meant for comes back, so the operator can pick
     * the comparison again without the paste entering the session.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $included
     * @return array{include: list<string>, values: array<string, string>, current_config_file: string}
     */
    private function safeInput(array $payload, array $included): array
    {
        $values = [];
        foreach ((array) ($payload['values'] ?? []) as $key => $value) {
            if (! is_string($key) || ! is_string($value) || ! in_array($key, $included, true)) {
                continue;
            }
            $option = ClientOptionCatalog::get($key);
            if ($option === null || (bool) ($option['sensitive'] ?? false)) {
                continue;
            }
            $value = mb_substr($value, 0, 1024);
            if (ClientConfigService::containsControlCharacters($value)) {
                continue;
            }
            $values[$key] = $value;
        }

        $tier = $payload['current_config_file'] ?? '';

        return [
            'include' => $included,
            'values' => $values,
            'current_config_file' => is_string($tier) && in_array($tier, self::COMPARABLE_TIERS, true) ? $tier : '',
        ];
    }

    /**
     * Best-effort defaults from config/rustdesk.php (env-driven), so the form is pre-filled
     * with this deployment's ID/relay/API servers and public key.
     *
     * @return array{host: string, relay: string, api: string, key: string}
     */
    private function serverDefaults(Request $request): array
    {
        // The config string uses the bare host; the client supplies the standard hbbs ports.
        $strip = static fn (string $h): string => (string) preg_replace('/:(21116|21117)$/', '', trim($h));

        // Always the public half. This is the path that hands the key to every client, so
        // it is the one place a private key must never reach — see ServerKeyService.
        $key = app(ServerKeyService::class)->publicKey();

        $host = $strip((string) config('rustdesk.id_server', ''));
        $relay = $strip((string) config('rustdesk.relay_server', ''));
        $api = trim((string) config('rustdesk.api_server', ''));

        // Don't pre-fill the obvious loopback placeholders.
        if (str_starts_with($host, '127.0.0.1') || str_starts_with($host, 'localhost')) {
            $host = '';
        }
        if (str_starts_with($relay, '127.0.0.1') || str_starts_with($relay, 'localhost')) {
            $relay = '';
        }
        if ($api === '' || str_starts_with($api, 'http://127.0.0.1') || str_starts_with($api, 'http://localhost')) {
            $api = $request->getSchemeAndHttpHost();
        }

        return ['host' => $host, 'relay' => $relay, 'api' => $api, 'key' => $key];
    }
}
