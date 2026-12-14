<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * The administration sidebar, defined once.
 *
 * The menu used to live inside `admin/partials/sidebar.blade.php`, which meant three copies of the
 * same knowledge: the link list, the `hasPermission()` guards, and the `str_starts_with()` checks
 * that decide which item is highlighted. A renamed route or a tightened permission had to be
 * changed in all three, and nothing failed when it was not — an item simply stopped being
 * highlighted, or a delegate kept a link to a page that would 403.
 *
 * A group is a collapsible section of the sidebar; an item is one page. Every item names the
 * permission its route is guarded by, so the menu can be shown without repeating that knowledge,
 * and the route patterns that make it the current page, so highlighting is data too. The setup
 * guide reads the same labels where it names a page, so the guide and the menu cannot disagree.
 *
 * Hints are the term the page used to be called. RustDesk's own vocabulary is deliberately kept
 * (a "strategy" is a RustDesk strategy), so someone following a RustDesk guide can still find it.
 */
final class AdminMenu
{
    /**
     * Prefix for the secondary hint on a renamed item. Rendered as a tooltip and as text that
     * only assistive technology reads (and that the sidebar filter matches on).
     */
    public const HINT_PREFIX = 'Previously: ';

    /**
     * Groups in display order, items in display order.
     *
     * `active` holds route-name patterns (Laravel `Str::is` syntax); `except` removes names the
     * broader patterns would otherwise claim, which is what keeps "All devices" from lighting up
     * on the pending-approval queue.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     hint: string|null,
     *     items: list<array{
     *         key: string,
     *         label: string,
     *         hint: string|null,
     *         icon: string,
     *         route: string,
     *         permission: string,
     *         active: list<string>,
     *         except: list<string>
     *     }>
     * }>
     */
    public static function groups(): array
    {
        return [
            [
                'key' => 'home',
                'label' => 'Home',
                'hint' => 'Overview',
                'items' => [
                    self::item('dashboard', 'Dashboard', null, 'ri-dashboard-line', 'admin.dashboard', 'dashboard.view', ['admin.dashboard']),
                    self::item('setup', 'Setup guide', null, 'ri-route-line', 'admin.setup', 'dashboard.view', ['admin.setup']),
                ],
            ],
            [
                'key' => 'devices',
                'label' => 'Devices',
                'hint' => 'Fleet',
                'items' => [
                    // The fleet itself: every device, the approval queue that feeds it, the groups
                    // it is organised into, and the two ways to reach one (a live session or the
                    // browser client).
                    self::item('devices', 'All devices', 'Devices', 'ri-computer-line', 'admin.devices.index', 'devices.view', ['admin.devices.*'], ['admin.devices.pending', 'admin.devices.approve', 'admin.devices.reject', 'admin.devices.connect', 'admin.devices.connect.frame']),
                    self::item('pending', 'Waiting for approval', 'Pending devices', 'ri-shield-check-line', 'admin.devices.pending', 'deploy.view', ['admin.devices.pending', 'admin.devices.approve', 'admin.devices.reject']),
                    self::item('device-groups', 'Device groups', null, 'ri-stack-line', 'admin.device-groups.index', 'device_groups.view', ['admin.device-groups.*']),
                    self::item('sessions', 'Active sessions', 'Live sessions', 'ri-base-station-line', 'admin.sessions.index', 'sessions.view', ['admin.sessions.*']),
                    self::item('remote', 'Connect in browser', 'Remote control', 'ri-remote-control-line', 'admin.remote', 'devices.view', ['admin.remote', 'admin.remote.*']),
                ],
            ],
            [
                'key' => 'deploy',
                'label' => 'Deploy & configure clients',
                'hint' => 'Fleet & Control',
                'items' => [
                    // Everything needed to put a client on a machine and tell it how to behave:
                    // connection details, the settings the server cannot push, the policy that
                    // can, and the token that authorises the enrollment.
                    self::item('client-config', 'Install & connect', 'Client config', 'ri-qr-code-line', 'admin.client-config.index', 'deploy.view', ['admin.client-config.index']),
                    self::item('client-options', 'Client settings builder', 'Available options', 'ri-list-check-2', 'admin.client-config.options', 'deploy.view', ['admin.client-config.options']),
                    self::item('strategies', 'Device policies', 'Strategies', 'ri-settings-5-line', 'admin.strategies.index', 'strategies.view', ['admin.strategies.*']),
                    self::item('deploy-tokens', 'Install tokens', 'Deploy tokens', 'ri-key-2-line', 'admin.deploy-tokens.index', 'deploy.view', ['admin.deploy-tokens.*']),
                    self::item('install-shares', 'Install links', null, 'ri-link-m', 'admin.install-shares.index', 'deploy.view', ['admin.install-shares.*']),
                ],
            ],
            [
                'key' => 'people',
                'label' => 'People',
                'hint' => 'People & access',
                'items' => [
                    self::item('users', 'Users', null, 'ri-user-line', 'admin.users.index', 'users.view', ['admin.users.*']),
                    self::item('groups', 'User groups', null, 'ri-group-line', 'admin.groups.index', 'groups.view', ['admin.groups.*']),
                    // Who may reach which device — the enforced rule list and its tester.
                    self::item('access-rules', 'Connection rules', 'Access rules', 'ri-shield-keyhole-line', 'admin.access-rules.index', 'access_rules.view', ['admin.access-rules.*', 'admin.control-roles.*']),
                    self::item('address-books', 'Shared address books', 'Address books', 'ri-book-2-line', 'admin.address-books.index', 'address_books.view', ['admin.address-books.*']),
                    self::item('roles', 'Admin roles', null, 'ri-shield-user-line', 'admin.roles.index', 'roles.view', ['admin.roles.*']),
                ],
            ],
            [
                'key' => 'identity',
                'label' => 'Sign-in & identity',
                'hint' => 'Integrations',
                'items' => [
                    // One subject: how someone proves who they are. The mapping page is useless
                    // without a provider, so they sit together instead of in two groups.
                    self::item('sso', 'Single sign-on', 'OAuth providers', 'ri-shield-keyhole-line', 'admin.oauth-providers.index', 'oauth.view', ['admin.oauth-providers.*']),
                    self::item('ldap', 'LDAP / Active Directory', null, 'ri-building-2-line', 'admin.ldap.index', 'ldap.view', ['admin.ldap.*']),
                    self::item('sso-mappings', 'SSO role mapping', 'SSO role mappings', 'ri-git-merge-line', 'admin.sso-role-mappings.index', 'sso_mappings.view', ['admin.sso-role-mappings.*']),
                ],
            ],
            [
                'key' => 'activity',
                'label' => 'Activity & audit',
                'hint' => 'Audit & safety',
                'items' => [
                    // History first (what happened), then what an operator acts on (alerts,
                    // recordings).
                    self::item('audit-connections', 'Connection history', 'Connections', 'ri-history-line', 'admin.audit.connections', 'audit.view', ['admin.audit.connections', 'admin.audit.connections.export']),
                    self::item('audit-files', 'File transfers', null, 'ri-file-transfer-line', 'admin.audit.files', 'audit.view', ['admin.audit.files', 'admin.audit.files.export']),
                    self::item('audit-logins', 'Sign-in history', 'Login activity', 'ri-login-circle-line', 'admin.audit.logins', 'audit.view', ['admin.audit.logins', 'admin.audit.logins.export']),
                    self::item('console-audit', 'Admin actions', 'Console operations', 'ri-terminal-box-line', 'admin.console-audit.index', 'audit.view', ['admin.console-audit.*']),
                    self::item('alarms', 'Alerts', 'Alarms', 'ri-alarm-warning-line', 'admin.alarms.index', 'alarms.view', ['admin.alarms.*']),
                    self::item('recordings', 'Session recordings', 'Recordings', 'ri-film-line', 'admin.recordings.index', 'recordings.view', ['admin.recordings.*']),
                ],
            ],
            [
                'key' => 'integrations',
                'label' => 'Integrations',
                'hint' => null,
                'items' => [
                    // Machine-to-machine access only; people-facing identity moved to Sign-in.
                    self::item('api-keys', 'API keys', null, 'ri-code-box-line', 'admin.api-keys.index', 'api_keys.view', ['admin.api-keys.*']),
                    self::item('webhooks', 'Webhooks', null, 'ri-send-plane-line', 'admin.webhooks.index', 'webhooks.view', ['admin.webhooks.*']),
                ],
            ],
            [
                'key' => 'system',
                'label' => 'System',
                'hint' => null,
                'items' => [
                    self::item('settings', 'Settings', null, 'ri-tools-line', 'admin.settings.index', 'settings.view', ['admin.settings.*']),
                    self::item('support', 'Support report', null, 'ri-bug-line', 'admin.support', 'settings.view', ['admin.support', 'admin.support.download']),
                    self::item('about', 'About', null, 'ri-information-line', 'admin.about', 'settings.view', ['admin.about']),
                    self::item('logs', 'Server logs', 'Application log', 'ri-file-list-3-line', 'admin.logs.index', 'settings.view', ['admin.logs.*']),
                    self::item('diagnostics', 'Diagnostics', 'Remote diagnostics', 'ri-stethoscope-line', 'admin.web-client.diagnostics', 'settings.view', ['admin.web-client.*']),
                ],
            ],
        ];
    }

    /**
     * The groups a user may see, in display order.
     *
     * An item is shown only when its permission is held, and a group with nothing left to show is
     * dropped rather than rendered as an empty header.
     *
     * @return list<array{
     *     key: string,
     *     label: string,
     *     hint: string|null,
     *     items: list<array{
     *         key: string,
     *         label: string,
     *         hint: string|null,
     *         icon: string,
     *         route: string,
     *         permission: string,
     *         active: list<string>,
     *         except: list<string>
     *     }>
     * }>
     */
    public static function visibleFor(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $visible = [];

        foreach (self::groups() as $group) {
            $items = array_values(array_filter(
                $group['items'],
                static fn (array $item): bool => $user->hasPermission($item['permission']),
            ));

            if ($items === []) {
                continue;
            }

            $group['items'] = $items;
            $visible[] = $group;
        }

        return $visible;
    }

    /**
     * Whether the given route name is the page this item points at.
     *
     * Exceptions are evaluated last so a broad pattern (`admin.devices.*`) can be narrowed by
     * naming the pages another item owns.
     */
    public static function matchesRouteName(array $item, string $routeName): bool
    {
        $active = false;
        foreach ($item['active'] as $pattern) {
            if (Str::is($pattern, $routeName)) {
                $active = true;
                break;
            }
        }

        if (! $active) {
            return false;
        }

        foreach ($item['except'] as $pattern) {
            if (Str::is($pattern, $routeName)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the request is currently rendering this item's page.
     *
     * @param  array{active: list<string>, except: list<string>}  $item
     */
    public static function matches(array $item, Request $request): bool
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        $name = $route->getName();

        return is_string($name) && self::matchesRouteName($item, $name);
    }

    /**
     * The item label for a route, or null when the page is not on the menu.
     */
    public static function labelFor(string $routeName): ?string
    {
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['route'] === $routeName) {
                    return $item['label'];
                }
            }
        }

        return null;
    }

    /**
     * The breadcrumb text for a page: "Group / Item", plus an optional leaf such as a record name.
     *
     * Page headers read this instead of repeating the menu wording, so a rename cannot leave a
     * page claiming to be somewhere the menu does not.
     */
    public static function trail(string $routeName, ?string $leaf = null): string
    {
        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['route'] !== $routeName) {
                    continue;
                }

                $trail = [$group['label'], $item['label']];
                if ($leaf !== null && $leaf !== '') {
                    $trail[] = $leaf;
                }

                return implode(' / ', $trail);
            }
        }

        return '';
    }

    /**
     * @param  list<string>  $active
     * @param  list<string>  $except
     * @return array{key: string, label: string, hint: string|null, icon: string, route: string, permission: string, active: list<string>, except: list<string>}
     */
    private static function item(
        string $key,
        string $label,
        ?string $hint,
        string $icon,
        string $route,
        string $permission,
        array $active,
        array $except = [],
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'hint' => $hint,
            'icon' => $icon,
            'route' => $route,
            'permission' => $permission,
            'active' => $active,
            'except' => $except,
        ];
    }
}
