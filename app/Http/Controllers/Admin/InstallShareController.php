<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InstallShareLink;
use App\Services\AdminScopeService;
use App\Services\InstallShareService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Install links: the console page that hands this server's install instructions to people who
 * have no account here.
 *
 * Reading the page needs `deploy.view`, like the other deployment pages. Creating, revoking and
 * flipping the server-wide switch need `deploy.share`, a permission of its own: minting a public
 * URL is not the same authority as issuing an enrollment credential, so an operator may grant one
 * without the other. It is deliberately a server-wide action — a link publishes the deployment's
 * connection details to anyone holding the address and is scoped by no user, device or group — so
 * the route middleware (`CheckPermission::UNRESTRICTED_MUTATIONS`) admits only an unrestricted
 * administrator to it, and this page mirrors that rule when deciding what to render.
 *
 * The plaintext token is shown exactly once, in the session immediately after creation. It is
 * never written to a log and never rendered again: only its SHA-256 digest is stored.
 */
class InstallShareController extends Controller
{
    /** The longest a link created from an exact date may live, in days. */
    public const MAX_DATE_DAYS = 365;

    /** The most views an administrator may allow, so a link is never accidentally eternal. */
    public const MAX_VIEWS = 1000;

    /** The expiry the create form pre-selects: long enough for a rollout, short enough to die. */
    public const DEFAULT_PRESET = '7d';

    public function __construct(
        private readonly InstallShareService $shares,
        private readonly AdminScopeService $scope,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        $links = InstallShareLink::query()
            ->with('creator:id,username')
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('admin.install_shares.index', [
            'links' => $links,
            'enabled' => $this->shares->enabled(),
            'presets' => InstallShareService::LIFETIME_PRESETS,
            'datePreset' => InstallShareService::PRESET_DATE,
            'defaultPreset' => self::DEFAULT_PRESET,
            'defaultDate' => Carbon::today()->addDays(7)->toDateString(),
            'maxDate' => Carbon::today()->addDays(self::MAX_DATE_DAYS)->toDateString(),
            'maxViews' => self::MAX_VIEWS,
            // Flashed once, right after creation, and gone on the next request.
            'newUrl' => $request->session()->get('install_share_url'),
            'canShare' => $user?->hasPermission('deploy.share') ?? false,
            'canManage' => $user !== null
                && $user->hasPermission('deploy.share')
                && $this->scope->isUnrestricted($user, 'deploy.share'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $this->shares->enabled()) {
            return redirect()
                ->route('admin.install-shares.index')
                ->withErrors(['enabled' => 'Turn public install links on before creating one.']);
        }

        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:120'],
            'lifetime' => ['required', 'string', Rule::in([
                ...array_keys(InstallShareService::LIFETIME_PRESETS),
                InstallShareService::PRESET_DATE,
            ])],
            'expires_on' => [
                'nullable',
                'required_if:lifetime,'.InstallShareService::PRESET_DATE,
                'date',
                'after_or_equal:today',
                'before_or_equal:'.now()->addDays(self::MAX_DATE_DAYS)->toDateString(),
            ],
            'max_views' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_VIEWS],
        ]);

        $lifetime = (string) $data['lifetime'];
        $expiresAt = $lifetime === InstallShareService::PRESET_DATE
            ? InstallShareService::expiryForDate((string) $data['expires_on'])
            : InstallShareService::expiryForPreset($lifetime);

        if ($expiresAt === null) {
            // A preset changed out from under the form: refuse rather than create an unbounded link.
            return redirect()
                ->route('admin.install-shares.index')
                ->withErrors(['lifetime' => 'Choose how long the link should stay usable.']);
        }

        $issued = $this->shares->issue(
            $request->user(),
            [
                'label' => $data['label'] ?? null,
                'expires_at' => $expiresAt,
                'max_views' => isset($data['max_views']) ? (int) $data['max_views'] : null,
            ],
            $request->ip(),
        );

        return redirect()
            ->route('admin.install-shares.index')
            ->with('status', 'Install link created. Copy it now — the address is not shown again.')
            ->with('install_share_url', route('install-share.show', ['token' => $issued['token']]));
    }

    public function revoke(Request $request, InstallShareLink $installShare): RedirectResponse
    {
        $this->shares->revoke($request->user(), $installShare, $request->ip());

        return redirect()
            ->route('admin.install-shares.index')
            ->with('status', 'Install link revoked. It now answers like any unknown address.');
    }

    public function setting(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', Rule::in(['0', '1'])],
        ]);

        $enabled = (string) $data['enabled'] === '1';
        $this->shares->setEnabled($enabled);

        return redirect()
            ->route('admin.install-shares.index')
            ->with('status', $enabled
                ? 'Public install links are on.'
                : 'Public install links are off. Existing links answer 404 until this is on again.');
    }
}
