<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\SystemSettings;
use App\Support\DashboardAnnouncement;
use App\Support\EnvironmentSource;
use App\Support\SettingsCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The settings screen: tabs of environment-backed values shown read-only with their source,
 * the SMTP form (stored in `system_settings`, applied where the environment leaves a gap), the
 * dashboard announcement and, under Advanced, the raw key/value table. All of them persist into
 * `system_settings`; the two sections that own keys are the only writers for those keys.
 */
class SettingController extends Controller
{
    /**
     * Keys a dedicated page owns. The generic editor neither shows nor deletes them: the page's
     * own switch is the only place they change, so saving Settings cannot silently disable a
     * feature that has one.
     *
     * @var array<int, string>
     */
    private const PAGE_OWNED_KEYS = [
        'install_share.enabled',
    ];

    /**
     * Keys reserved for the dashboard announcement section. They are listed here for the same
     * reason as the SMTP and page-owned keys: the generic editor deletes every row it does not
     * post, so a section whose keys were not excluded would lose its content on the next
     * unrelated save.
     *
     * @var array<int, string>
     */
    private const ANNOUNCEMENT_KEYS = [
        DashboardAnnouncement::KEY_TEXT,
        DashboardAnnouncement::KEY_LEVEL,
    ];

    public function index(SettingsCatalog $catalog, SystemSettings $settings, EnvironmentSource $env): View
    {
        // The generic grid shows only keys with no dedicated section or page; the others are
        // edited where their own labels and help text live.
        $raw = SystemSetting::whereNotIn('key', array_merge(
            SystemSettings::smtpKeys(),
            self::PAGE_OWNED_KEYS,
            self::ANNOUNCEMENT_KEYS,
        ))->orderBy('key')->get();

        $rawMap = [];
        foreach ($raw as $row) {
            $rawMap[$row->key] = (string) $row->value;
        }

        // For each SMTP field: the stored value, and the environment variable that overrides
        // it when one is set. The password is never sent back, from either source.
        $smtp = [];
        foreach ($settings->smtpForm() as $key => $stored) {
            $var = SystemSettings::SMTP_ENV[$key];
            $envValue = $env->value($var);
            $smtp[$key] = [
                'value' => $key === SystemSettings::SMTP_PASSWORD ? '' : ($envValue ?? $stored),
                'env' => $envValue !== null ? $var : null,
                'var' => $var,
            ];
        }

        $announcement = app(DashboardAnnouncement::class)->current();

        return view('admin.settings.index', [
            'tabs' => $catalog->tabs(),
            'connection' => $catalog->connection(),
            'rawSettings' => $rawMap,
            'smtp' => $smtp,
            'smtpPasswordSaved' => $settings->hasSecret(SystemSettings::SMTP_PASSWORD),
            'announcement' => $announcement,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'setting_keys' => ['nullable', 'array', 'max:500'],
            'setting_keys.*' => ['nullable', 'string', 'max:255'],
            'setting_values' => ['nullable', 'array', 'max:500'],
            'setting_values.*' => ['nullable', 'string', 'max:65535'],
        ]);

        $keys = $request->input('setting_keys', []);
        $values = $request->input('setting_values', []);
        // Keys with a dedicated section or page are never stored through the generic grid: the
        // section or page that owns them is the only writer, so this save cannot silently switch
        // a feature off or wipe an announcement.
        $reserved = array_merge(SystemSettings::smtpKeys(), self::PAGE_OWNED_KEYS, self::ANNOUNCEMENT_KEYS);

        $seen = [];
        foreach ($keys as $i => $key) {
            $key = trim((string) $key);
            if ($key === '' || in_array($key, $reserved, true)) {
                continue;
            }
            $seen[] = $key;
            SystemSetting::updateOrCreate(
                ['key' => $key],
                ['value' => (string) ($values[$i] ?? '')]
            );
        }

        // Remove generic settings that were deleted from the editor.
        SystemSetting::whereNotIn('key', array_merge($seen, $reserved))->delete();

        return response()->json([]);
    }

    /**
     * The dashboard announcement: Markdown text plus a tone. An empty text removes the notice.
     */
    public function updateAnnouncement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'announcement' => ['nullable', 'string', 'max:'.DashboardAnnouncement::MAX_LENGTH],
            'level' => ['nullable', Rule::in(DashboardAnnouncement::LEVELS)],
        ]);

        app(DashboardAnnouncement::class)->save(
            (string) ($data['announcement'] ?? ''),
            (string) ($data['level'] ?? 'info'),
        );

        return response()->json([]);
    }

    public function updateSmtp(Request $request, SystemSettings $settings, EnvironmentSource $env): JsonResponse
    {
        $data = $request->validate([
            'host' => ['nullable', 'string', 'max:255'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'clear_password' => ['nullable', 'boolean'],
            'from' => ['nullable', 'email', 'max:255'],
            'encryption' => ['nullable', Rule::in(['', 'tls', 'ssl', 'none'])],
        ]);

        $map = [
            SystemSettings::SMTP_HOST => $data['host'] ?? '',
            SystemSettings::SMTP_PORT => isset($data['port']) ? (string) $data['port'] : '',
            SystemSettings::SMTP_USERNAME => $data['username'] ?? '',
            SystemSettings::SMTP_FROM => $data['from'] ?? '',
            SystemSettings::SMTP_ENCRYPTION => $data['encryption'] ?? '',
        ];

        // Only overwrite the password when a new value is supplied, or clear it on request.
        if (! empty($data['password'])) {
            $map[SystemSettings::SMTP_PASSWORD] = (string) $data['password'];
        } elseif (! empty($data['clear_password'])) {
            $map[SystemSettings::SMTP_PASSWORD] = '';
        }

        foreach ($map as $key => $value) {
            // A field pinned by the environment is shown read-only and is not part of the
            // submitted form; never let a crafted request store a shadow value under it.
            if ($env->isSet(SystemSettings::SMTP_ENV[$key])) {
                continue;
            }
            $settings->put($key, $value);
        }

        return response()->json([]);
    }
}
