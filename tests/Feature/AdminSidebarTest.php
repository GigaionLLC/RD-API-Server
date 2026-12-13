<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\Device;
use App\Models\Strategy;
use App\Models\User;
use App\Support\AdminMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The admin sidebar, read from its definition (`App\Support\AdminMenu`) rather than from the
 * Blade.
 *
 * The point of the definition is that a menu entry cannot drift from the route it opens: these
 * tests walk every item, so a removed route, a tightened permission or an active pattern that
 * steals another item's highlight fails here instead of shipping a link that 403s or a page that
 * claims to be somewhere else.
 */
class AdminSidebarTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'username' => 'nav-admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    /** @param list<string> $permissions */
    private function delegate(array $permissions): User
    {
        $role = AdminRole::create([
            'name' => 'Navigation delegate',
            'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [],
            'perms' => $permissions,
        ]);

        $user = User::create([
            'username' => 'nav-delegate',
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);
        $user->adminRoles()->attach($role);

        return $user;
    }

    public function test_a_full_administrator_sees_every_group_and_item_in_the_defined_order(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.dashboard'));

        $response->assertOk();

        $expected = [];
        foreach (AdminMenu::groups() as $group) {
            $expected[] = $group['label'];
            foreach ($group['items'] as $item) {
                $expected[] = $item['label'];
            }
        }

        $response->assertSeeInOrder($expected);
    }

    public function test_a_delegate_does_not_get_an_item_its_role_cannot_open(): void
    {
        $response = $this->actingAs($this->delegate(['devices.view']))->get(route('admin.devices.index'));

        $response->assertOk()
            ->assertSee('All devices')
            // devices.view, but not deploy.view.
            ->assertDontSee('Waiting for approval')
            ->assertDontSee('Install tokens')
            ->assertDontSee('Device policies')
            ->assertDontSee('Settings');
    }

    public function test_a_group_with_nothing_left_to_show_is_not_rendered(): void
    {
        $response = $this->actingAs($this->delegate(['devices.view']))->get(route('admin.devices.index'));

        $response->assertOk()
            ->assertSee('aria-controls="nav-devices-items"', false)
            ->assertDontSee('aria-controls="nav-home-items"', false)
            ->assertDontSee('aria-controls="nav-people-items"', false)
            ->assertDontSee('aria-controls="nav-identity-items"', false)
            ->assertDontSee('aria-controls="nav-activity-items"', false)
            ->assertDontSee('aria-controls="nav-integrations-items"', false)
            ->assertDontSee('aria-controls="nav-system-items"', false);
    }

    public function test_the_menu_renders_every_group_expanded_so_it_works_without_javascript(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->getContent();
        $nav = Str::between($html, '<nav class="rd-nav"', '</nav>');

        $this->assertSame(
            count(AdminMenu::groups()),
            substr_count($nav, 'aria-expanded="true"'),
            'Every group starts expanded; only the browser collapses what the operator chose to close.',
        );
        $this->assertStringNotContainsString('aria-expanded="false"', $nav);
    }

    public function test_the_current_page_is_marked_and_only_its_group_is_current(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.strategies.index'));

        $response->assertOk()
            ->assertSee('class="rd-nav__group is-current" data-nav-group="deploy"', false)
            ->assertSeeInOrder([
                'aria-controls="nav-deploy-items"',
                'Deploy & configure clients',
                'aria-current="page"',
                'Device policies',
            ], false);

        $this->assertSame(1, substr_count($response->getContent(), 'aria-current="page"'));
    }

    public function test_a_detail_page_keeps_its_list_item_current(): void
    {
        $strategy = Strategy::create([
            'name' => 'Locked down',
            'enabled' => true,
            'options' => [],
            'modified_at' => 1,
        ]);

        $response = $this->actingAs($this->admin())->get(route('admin.strategies.edit', $strategy));

        $response->assertOk()
            ->assertSee('aria-current="page"', false)
            ->assertSeeInOrder(['aria-current="page"', 'Device policies'], false);
    }

    public function test_the_approval_queue_does_not_light_up_all_devices(): void
    {
        $device = Device::create(['rustdesk_id' => 'pending1', 'uuid' => 'pending-uuid']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.devices.pending'))
            ->assertOk()
            ->assertSeeInOrder(['aria-current="page"', 'Waiting for approval'], false)
            ->assertSee('class="rd-nav__group is-current" data-nav-group="devices"', false);

        // The device detail page belongs to "All devices", not to the queue.
        $this->actingAs($admin)
            ->get(route('admin.devices.edit', $device))
            ->assertOk()
            ->assertSeeInOrder(['aria-current="page"', 'All devices'], false);
    }

    public function test_the_sidebar_offers_a_filter_that_matches_an_older_page_name(): void
    {
        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('for="rdNavFilter"', false)
            ->assertSee('Find a page')
            ->assertSee('data-nav-filter', false)
            ->assertSee('Previously: Strategies')
            ->assertSee('title="Previously: Strategies"', false);
    }

    public function test_every_menu_route_exists_and_carries_the_permission_the_menu_declares(): void
    {
        foreach (AdminMenu::groups() as $group) {
            foreach ($group['items'] as $item) {
                $this->assertTrue(
                    Route::has($item['route']),
                    "The \"{$group['label']}\" group links to a route that does not exist: {$item['route']}",
                );

                $this->assertSame(
                    $item['permission'],
                    $this->permissionForRoute($item['route']),
                    "{$item['route']} is guarded by a different permission than the menu entry \"{$item['label']}\" declares.",
                );
            }
        }
    }

    public function test_each_menu_route_resolves_to_exactly_one_item(): void
    {
        $claimed = [];

        foreach (AdminMenu::groups() as $group) {
            foreach ($group['items'] as $item) {
                $this->assertTrue(
                    AdminMenu::matchesRouteName($item, $item['route']),
                    "\"{$item['label']}\" does not treat its own route {$item['route']} as current.",
                );

                foreach ($claimed as $earlier) {
                    $this->assertFalse(
                        AdminMenu::matchesRouteName($earlier, $item['route']),
                        "{$item['route']} is claimed by both \"{$earlier['label']}\" and \"{$item['label']}\"; narrow the earlier item's active patterns with `except`.",
                    );
                }

                $claimed[] = $item;
            }
        }

        $this->assertNotSame([], $claimed);
    }

    private function permissionForRoute(string $name): ?string
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, "Route {$name} is not registered.");

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                return substr($middleware, strlen('permission:'));
            }
        }

        return null;
    }
}
