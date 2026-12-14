<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * The self-service sidebar (`/me`), defined once.
 *
 * The same reasoning as `AdminMenu`: the link list and the highlighting rules are data, so a
 * renamed route cannot leave the menu pointing at nothing while still claiming to be current.
 * Unlike the console menu there are no permissions to filter on — every account may open every
 * `/me` page — so the only optional entry is a page another component may not have shipped.
 */
final class MeMenu
{
    /**
     * Items in display order.
     *
     * `active` holds route-name patterns (Laravel `Str::is` syntax). An item whose route is not
     * registered is omitted: this is how the install page joins the menu only when the feature
     * is present, without the layout having to know about it.
     *
     * @return list<array{key: string, label: string, icon: string, route: string, description: string, active: list<string>}>
     */
    public static function items(): array
    {
        $items = [
            [
                'key' => 'profile',
                'label' => 'Profile & security',
                'icon' => 'ri-user-settings-line',
                'route' => 'me.index',
                'description' => 'Password, two-factor, linked identities',
                'active' => ['me.index', 'me.two-factor.*'],
            ],
            [
                'key' => 'sessions',
                'label' => 'Sessions & sign-ins',
                'icon' => 'ri-history-line',
                'route' => 'me.sessions.index',
                'description' => 'Browsers and RustDesk clients using this account',
                'active' => ['me.sessions.*'],
            ],
            [
                'key' => 'devices',
                'label' => 'My devices',
                'icon' => 'ri-computer-line',
                'route' => 'me.devices.index',
                'description' => 'Devices you own',
                'active' => ['me.devices.*'],
            ],
            [
                'key' => 'address-books',
                'label' => 'My address books',
                'icon' => 'ri-contacts-book-line',
                'route' => 'me.address-books.index',
                'description' => 'Personal book and books shared with you',
                'active' => ['me.address-books.*'],
            ],
            [
                'key' => 'install',
                'label' => 'Install the client',
                'icon' => 'ri-download-2-line',
                'route' => 'me.install',
                'description' => 'Set up RustDesk on a machine',
                'active' => ['me.install'],
            ],
        ];

        return array_values(array_filter(
            $items,
            static fn (array $item): bool => \Illuminate\Support\Facades\Route::has($item['route']),
        ));
    }

    /**
     * The breadcrumb text for a page: "My account / Item", plus an optional leaf such as a book
     * name. Page headers read this instead of repeating the sidebar wording.
     */
    public static function trail(string $routeName, ?string $leaf = null): string
    {
        foreach (self::items() as $item) {
            if ($item['route'] !== $routeName) {
                continue;
            }

            $trail = ['My account', $item['label']];
            if ($leaf !== null && $leaf !== '') {
                $trail[] = $leaf;
            }

            return implode(' / ', $trail);
        }

        return '';
    }

    /**
     * Whether the item is the page being viewed.
     */
    public static function matches(array $item, Request $request): bool
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return false;
        }

        $name = $route->getName();
        if (! is_string($name)) {
            return false;
        }

        foreach ($item['active'] as $pattern) {
            if (Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
