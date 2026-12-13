<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Strategy;
use App\Services\AdminScopeService;
use App\Services\ClientConfigService;
use App\Services\ServerKeyService;
use App\Support\ClientOptionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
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
     * Read-only catalog of every client option RustDesk 1.5.5 defines, with the apply routes that
     * can reach it. Nothing is read from a strategy here, so no stored value — and no secret —
     * can reach this page. The only input is optional GET filter parameters, which merely
     * pre-select the filter controls: filtering runs in the page, so the whole table is
     * server-rendered and stays complete without JavaScript.
     */
    public function options(Request $request): View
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

        return view('admin.client_config.options', [
            'rows' => $this->optionRows(),
            'filters' => $filters,
            'routeLabels' => self::ROUTE_LABELS,
            'tierLabels' => self::TIER_LABELS,
        ]);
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

        $response = response()->view('admin.client_config.index', compact(
            'host', 'relay', 'api', 'key', 'configString', 'installer', 'installerProblems', 'qrSvg',
            'unlockPin', 'strategies', 'strategyId', 'selectedStrategy', 'installScript',
            'pinCommands', 'scriptWarning'
        ));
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
     * its config layers) and then by key.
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
                    'min_client' => $option['min_client'] ?? null,
                    'note' => $option['note'] ?? null,
                ];
            })
            ->sortBy([['tier_rank', 'asc'], ['key', 'asc']])
            ->values()
            ->all();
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
