<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\OauthProvider;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Support\AdminMenu;
use App\Support\ClientVersion;

/**
 * The admin console's setup guide: the order a deployment is configured in, why each step
 * matters, and whether this installation has already done it.
 *
 * Read-only by design. No step is a stored checkbox: every answer is a cheap `exists()` query
 * or an environment read, so the guide cannot drift from reality when an operator later clears
 * a default group, disables a strategy or empties a group on the page it links to. The controller
 * and the dashboard card both build their numbers here, so they never disagree.
 *
 * A step whose target page the signed-in user may not view is dropped rather than shown as
 * broken — a delegate who cannot open Device groups should not be told they are missing. Progress
 * is therefore counted over the steps that user can see and act on.
 */
class SetupGuide
{
    public function __construct(private readonly ServerKeyService $keys) {}

    /**
     * Every step this user may see, in the recommended order: connect first, then policy,
     * then the optional extras.
     *
     * @return list<array{key: string, title: string, why: string, required: bool, done: bool|null,
     *                    detail: string, icon: string, link: string, route: string, permission: string|null}>
     */
    public function steps(User $user, bool $includeOptional = true): array
    {
        $steps = [];

        foreach ($this->definitions() as $definition) {
            if (! $includeOptional && ! $definition['required']) {
                continue;
            }

            if ($definition['permission'] !== null && ! $user->hasPermission($definition['permission'])) {
                continue;
            }

            $state = ($definition['state'])($user);

            $steps[] = [
                'key' => $definition['key'],
                'title' => $definition['title'],
                'why' => $definition['why'],
                'required' => $definition['required'],
                'done' => $state['done'],
                'detail' => $state['detail'],
                'icon' => $definition['icon'],
                'link' => $definition['link'],
                'route' => $definition['route'],
                'permission' => $definition['permission'],
            ];
        }

        return $steps;
    }

    /**
     * How many of the required steps are done, over the steps that were actually built.
     *
     * @param  list<array{required: bool, done: bool|null}>  $steps
     * @return array{done: int, total: int, remaining: int}
     */
    public function progress(array $steps): array
    {
        $required = array_filter($steps, static fn (array $step): bool => $step['required']);
        $done = count(array_filter($required, static fn (array $step): bool => $step['done'] === true));

        return [
            'done' => $done,
            'total' => count($required),
            'remaining' => count($required) - $done,
        ];
    }

    /**
     * The dashboard card's numbers. Optional steps are never built, so this costs the three
     * cheap queries the required steps need — devices, device groups, the default strategy —
     * and nothing else.
     *
     * @return array{done: int, total: int, remaining: int}
     */
    public function summary(User $user): array
    {
        return $this->progress($this->steps($user, false));
    }

    /**
     * The step table, evaluated lazily: a definition is a description plus a closure that
     * answers "done?" from the current state, so listing ten steps does not run ten queries
     * the caller may not need.
     *
     * @return list<array{key: string, title: string, why: string, required: bool, icon: string,
     *                    link: string, route: string, permission: string|null,
     *                    state: callable(User): array{done: bool|null, detail: string}}>
     */
    private function definitions(): array
    {
        return [
            [
                'key' => 'server',
                'title' => 'Server connection details',
                'why' => 'Clients can only find this deployment if they know its ID server, its public key and the API address. Until those are set, a client keeps talking to the public RustDesk network instead of to you.',
                'required' => true,
                'icon' => 'ri-server-line',
                'link' => $this->pageLabel('admin.client-config.index'),
                'route' => 'admin.client-config.index',
                'permission' => 'deploy.view',
                'state' => fn (User $user): array => $this->serverState(),
            ],
            [
                'key' => 'two_factor',
                'title' => 'Secure your admin account',
                'why' => 'This account can manage every device on the server. A second factor keeps it safe even when the password leaks.',
                'required' => true,
                'icon' => 'ri-shield-check-line',
                'link' => 'two-factor settings',
                'route' => 'admin.2fa.show',
                'permission' => null,
                'state' => fn (User $user): array => $this->twoFactorState($user),
            ],
            [
                'key' => 'clients',
                'title' => 'Get clients onto this server',
                'why' => 'A device exists here only after its client points at this server. Install & connect turns the connection details into a config string, a QR code and installer file names you can hand out.',
                'required' => true,
                'icon' => 'ri-computer-line',
                'link' => $this->pageLabel('admin.client-config.index'),
                'route' => 'admin.client-config.index',
                'permission' => 'deploy.view',
                'state' => fn (User $user): array => $this->clientsState(),
            ],
            [
                'key' => 'client_version',
                'title' => 'Clients are '.ClientVersion::floor().' or newer',
                'why' => 'Devices on an older client are not supported: newer settings reach only clients that understand them, and this server has no endpoints for pre-'.ClientVersion::floor().' clients. Devices are never blocked for their version — they are reported here so an upgrade can be finished.',
                'required' => true,
                'icon' => 'ri-smartphone-line',
                'link' => $this->pageLabel('admin.devices.index'),
                'route' => 'admin.devices.index',
                'permission' => 'devices.view',
                'state' => fn (User $user): array => $this->clientVersionState(),
            ],
            [
                'key' => 'device_group',
                'title' => 'Default device group',
                'why' => 'Groups are what you assign a strategy to and what the device list filters by. New devices land in the default group, so they are never left ungrouped.',
                'required' => true,
                'icon' => 'ri-stack-line',
                'link' => $this->pageLabel('admin.device-groups.index'),
                'route' => 'admin.device-groups.index',
                'permission' => 'device_groups.view',
                'state' => fn (User $user): array => $this->deviceGroupState(),
            ],
            [
                'key' => 'strategy',
                'title' => 'Default strategy',
                'why' => 'A device policy — a strategy, in RustDesk terms — is how this server pushes settings to clients without touching each machine. The default one applies to every device that has no more specific assignment.',
                'required' => true,
                'icon' => 'ri-settings-5-line',
                'link' => $this->pageLabel('admin.strategies.index'),
                'route' => 'admin.strategies.index',
                'permission' => 'strategies.view',
                'state' => fn (User $user): array => $this->strategyState(),
            ],
            [
                'key' => 'strategy_assignments',
                'title' => 'Assign strategies',
                'why' => 'An assignment narrows a strategy to one device group, user or device — the usual way to give, say, servers a stricter policy than workstations. Devices without one fall back to the default strategy.',
                'required' => false,
                'icon' => 'ri-git-branch-line',
                'link' => $this->pageLabel('admin.strategies.index'),
                'route' => 'admin.strategies.index',
                'permission' => 'strategies.view',
                'state' => fn (User $user): array => $this->assignmentState(),
            ],
            [
                'key' => 'users',
                'title' => 'Users and groups',
                'why' => 'People need an account on this server before they can sign in from a client and have their devices and address books kept together.',
                'required' => false,
                'icon' => 'ri-group-line',
                'link' => $this->pageLabel('admin.users.index'),
                'route' => 'admin.users.index',
                'permission' => 'users.view',
                'state' => fn (User $user): array => $this->usersState(),
            ],
            [
                'key' => 'sso',
                'title' => 'Single sign-on',
                'why' => 'OAuth/OIDC providers and LDAP let people sign in with the identity they already have, instead of creating another local password.',
                'required' => false,
                'icon' => 'ri-shield-keyhole-line',
                'link' => $this->pageLabel('admin.oauth-providers.index'),
                'route' => 'admin.oauth-providers.index',
                'permission' => 'oauth.view',
                'state' => fn (User $user): array => $this->ssoState(),
            ],
            [
                'key' => 'address_books',
                'title' => 'Address books',
                'why' => 'A shared address book gives a team one list of peers to connect to, rather than each person keeping their own.',
                'required' => false,
                'icon' => 'ri-book-2-line',
                'link' => $this->pageLabel('admin.address-books.index'),
                'route' => 'admin.address-books.index',
                'permission' => 'address_books.view',
                'state' => fn (User $user): array => $this->addressBookState(),
            ],
            [
                'key' => 'device_options',
                'title' => 'Settings a server cannot push',
                'why' => 'A few client settings have no server-side switch at all, so they have to be applied on the device. Client settings builder turns a selection into the commands and file edits that do it.',
                'required' => false,
                'icon' => 'ri-equalizer-line',
                'link' => $this->pageLabel('admin.client-config.options'),
                'route' => 'admin.client-config.options',
                'permission' => 'deploy.view',
                'state' => fn (User $user): array => [
                    'done' => null,
                    'detail' => 'Informational — nothing to check here. Open the page when a setting has to be applied on the device itself.',
                ],
            ],
        ];
    }

    /**
     * What the sidebar calls a page, so "Open …" on a step names the entry the operator has to
     * click. A page that is not on the menu falls back to its route name, which is loud enough to
     * be caught in review rather than silently inventing a second name for the same screen.
     */
    private function pageLabel(string $route): string
    {
        return AdminMenu::labelFor($route) ?? $route;
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function serverState(): array
    {
        $idServer = $this->isConfiguredEndpoint((string) config('rustdesk.id_server', ''));
        $relay = $this->isConfiguredEndpoint((string) config('rustdesk.relay_server', ''));
        $api = $this->isConfiguredEndpoint((string) config('rustdesk.api_server', ''));

        // The key itself is never printed — only whether a usable public half is configured.
        $key = match (true) {
            $this->keys->publicKey() !== '' => 'set',
            $this->keys->isMalformed() => 'not a valid RustDesk key',
            default => 'not set',
        };

        $parts = [
            'ID server: '.($idServer ? 'set' : 'not set'),
            'public key: '.$key,
            'API server: '.($api ? 'set' : 'not set'),
            'relay: '.($relay ? 'set' : 'optional, not set'),
        ];

        $done = $idServer && $api && $key === 'set';

        return [
            'done' => $done,
            'detail' => implode(' · ', $parts)
                .($done ? '' : ' — these come from the server environment, not from this console'),
        ];
    }

    /**
     * Whether an endpoint is real configuration rather than empty or the loopback placeholder
     * that config/rustdesk.php ships with.
     */
    private function isConfiguredEndpoint(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }

        $host = parse_url(str_contains($value, '://') ? $value : 'tcp://'.$value, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        return ! in_array(strtolower($host), ['127.0.0.1', 'localhost', '0.0.0.0', '[::1]', '::1'], true)
            && ! str_starts_with($host, '127.');
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function twoFactorState(User $user): array
    {
        $done = $user->hasActiveTotp();

        return [
            'done' => $done,
            'detail' => $done
                ? 'Two-factor sign-in is active for your account.'
                : 'Your account still signs in with a password only.',
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function clientsState(): array
    {
        $done = Device::query()->exists();

        return [
            'done' => $done,
            'detail' => $done
                ? 'Devices have contacted this server.'
                : 'No device has contacted this server yet.',
        ];
    }

    /**
     * Done when no device reports a client older than the supported floor.
     *
     * Three states, because "no device is too old" reads the same whether the fleet is current or
     * empty, and an operator needs to know which one they are looking at. Devices that have not
     * uploaded a version yet are counted as unknown, not as outdated — the floor is about what a
     * device reported, and an unreported version is not evidence of an old client.
     *
     * @return array{done: bool|null, detail: string}
     */
    private function clientVersionState(): array
    {
        $floor = ClientVersion::floor();
        $floorKey = ClientVersion::floorKey();

        $outdated = Device::query()
            ->whereNotNull('version_sort')
            ->where('version_sort', '<', $floorKey)
            ->count();
        $unknown = Device::query()
            ->where(fn ($query) => $query->whereNull('version')->orWhere('version', ''))
            ->count();

        if ($outdated > 0) {
            return [
                'done' => false,
                'detail' => $outdated.' '.($outdated === 1 ? 'device reports' : 'devices report')
                    .' a client older than '.$floor.'. Filter the device list by "Client older than '.$floor.'" to see them.',
            ];
        }

        if (Device::query()->doesntExist()) {
            return [
                'done' => false,
                'detail' => 'No device has reported a version yet.',
            ];
        }

        return [
            'done' => true,
            'detail' => 'Every device that reported a version runs '.$floor.' or newer.'
                .($unknown > 0 ? ' '.$unknown.' have not reported one yet.' : ''),
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function deviceGroupState(): array
    {
        $done = DeviceGroup::query()->where('is_default', true)->exists();

        return [
            'done' => $done,
            'detail' => $done
                ? 'New devices join the default group automatically.'
                : 'No device group is marked as the default.',
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function strategyState(): array
    {
        $default = Strategy::query()->where('is_default', true)->first();

        return [
            'done' => $default !== null && $default->enabled,
            'detail' => match (true) {
                $default === null => 'No strategy is marked as the default.',
                ! $default->enabled => 'The default strategy is disabled, so its settings are not pushed.',
                default => 'A default strategy is in place for every device without another assignment.',
            },
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function assignmentState(): array
    {
        $done = StrategyAssignment::query()->exists();

        return [
            'done' => $done,
            'detail' => $done
                ? 'At least one strategy is assigned to a group, user or device.'
                : 'Only the default strategy applies so far.',
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function usersState(): array
    {
        $done = User::query()->where('is_admin', false)->exists() || Group::query()->exists();

        return [
            'done' => $done,
            'detail' => $done
                ? 'Accounts or user groups exist besides the administrator.'
                : 'Only the administrator account exists so far.',
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function ssoState(): array
    {
        $done = OauthProvider::query()->where('enabled', true)->exists()
            || (bool) config('ldap.enabled', false);

        return [
            'done' => $done,
            'detail' => $done
                ? 'An identity provider is enabled.'
                : 'Accounts sign in with local passwords only.',
        ];
    }

    /**
     * @return array{done: bool|null, detail: string}
     */
    private function addressBookState(): array
    {
        $done = AddressBook::query()->where('is_shared', true)->exists();

        return [
            'done' => $done,
            'detail' => $done
                ? 'A shared address book exists.'
                : 'Every address book is private to its owner so far.',
        ];
    }
}
