<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\InstallShareLink;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\InstallShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Who may do what with install links.
 *
 * Reading the page is `deploy.view`, like the rest of the deployment area. Creating, revoking and
 * the server-wide switch are `deploy.share` — a permission of its own, because publishing a public
 * URL is not the same authority as issuing an enrollment credential — and only an unrestricted
 * administrator may exercise it, since the audience a link reaches is bounded by no user, device
 * or group.
 */
class InstallSharePermissionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $permissions
     */
    private function account(string $type, array $permissions, string $username = 'delegate'): User
    {
        $role = AdminRole::create([
            'name' => 'Role for '.$username,
            'type' => $type,
            'scope' => [],
            'perms' => $permissions,
        ]);

        $user = User::create([
            'username' => $username,
            'password' => 'secret12345',
            'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);
        $user->adminRoles()->attach($role);

        return $user;
    }

    private function fullAdmin(): User
    {
        return User::create([
            'username' => 'full-admin',
            'password' => 'secret12345',
            'is_admin' => true,
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function enable(): void
    {
        app(InstallShareService::class)->setEnabled(true);
    }

    public function test_a_guest_is_redirected_to_the_sign_in_page(): void
    {
        $this->get(route('admin.install-shares.index'))->assertRedirect(route('admin.login'));
    }

    public function test_an_account_without_deploy_view_cannot_see_the_page(): void
    {
        $user = $this->account(AdminRole::TYPE_INDIVIDUAL, ['devices.view']);

        $this->actingAs($user)
            ->get(route('admin.install-shares.index'))
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHasErrors('permission');
    }

    public function test_deploy_view_reads_the_page_but_cannot_create_or_revoke(): void
    {
        $this->enable();
        $viewer = $this->account(AdminRole::TYPE_INDIVIDUAL, ['deploy.view']);

        $this->actingAs($viewer)
            ->get(route('admin.install-shares.index'))
            ->assertOk()
            ->assertSee('Install links')
            ->assertDontSee('Create a link')
            ->assertDontSee('Turn sharing off');

        $this->actingAs($viewer)
            ->post(route('admin.install-shares.store'), ['lifetime' => '1d'])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->put(route('admin.install-shares.setting'), ['enabled' => '1'])
            ->assertForbidden();

        $link = app(InstallShareService::class)->issue(
            $this->fullAdmin(),
            ['label' => 'Existing', 'expires_at' => now()->addDay(), 'max_views' => null],
            '10.0.0.1',
        )['link'];

        $this->actingAs($viewer)
            ->delete(route('admin.install-shares.revoke', $link))
            ->assertForbidden();

        $this->assertSame(1, InstallShareLink::query()->count());
        $this->assertNull($link->fresh()->revoked_at);
    }

    public function test_deploy_edit_alone_does_not_grant_sharing(): void
    {
        $this->enable();
        $editor = $this->account(AdminRole::TYPE_INDIVIDUAL, ['deploy.view', 'deploy.edit']);

        $this->actingAs($editor)
            ->post(route('admin.install-shares.store'), ['lifetime' => '1d'])
            ->assertForbidden();

        $this->assertSame(0, InstallShareLink::query()->count());
    }

    public function test_a_group_scoped_deploy_share_cannot_publish_a_public_link(): void
    {
        $this->enable();
        // The role grants deploy.share, but its reach is a group: a public URL is not group-scoped.
        $delegate = $this->account(AdminRole::TYPE_GROUP, ['deploy.view', 'deploy.share']);

        $this->assertTrue($delegate->hasPermission('deploy.share'));

        $this->actingAs($delegate)
            ->get(route('admin.install-shares.index'))
            ->assertOk()
            ->assertDontSee('Create a link')
            ->assertSee('needs an administrator whose access is not limited');

        $this->actingAs($delegate)
            ->post(route('admin.install-shares.store'), ['lifetime' => '1d'])
            ->assertForbidden();

        $this->assertSame(0, InstallShareLink::query()->count());
    }

    public function test_a_global_role_with_deploy_share_can_create_and_switch_sharing(): void
    {
        $this->enable();
        $manager = $this->account(AdminRole::TYPE_GLOBAL, ['deploy.view', 'deploy.share'], 'global-manager');

        $this->actingAs($manager)
            ->post(route('admin.install-shares.store'), ['label' => 'Global role', 'lifetime' => '1h'])
            ->assertRedirect(route('admin.install-shares.index'))
            ->assertSessionHas('install_share_url');

        $this->assertSame(1, InstallShareLink::query()->count());

        $this->actingAs($manager)
            ->put(route('admin.install-shares.setting'), ['enabled' => '0'])
            ->assertRedirect(route('admin.install-shares.index'));

        $this->assertSame(
            '0',
            SystemSetting::query()->where('key', InstallShareLink::SETTING_ENABLED)->value('value'),
        );
    }

    public function test_a_full_administrator_can_do_everything(): void
    {
        $admin = $this->fullAdmin();

        $this->actingAs($admin)
            ->put(route('admin.install-shares.setting'), ['enabled' => '1'])
            ->assertRedirect(route('admin.install-shares.index'));

        $this->actingAs($admin)
            ->post(route('admin.install-shares.store'), ['label' => 'Admin link', 'lifetime' => '30d'])
            ->assertRedirect(route('admin.install-shares.index'));

        $link = InstallShareLink::query()->sole();

        $this->actingAs($admin)
            ->delete(route('admin.install-shares.revoke', $link))
            ->assertRedirect(route('admin.install-shares.index'));

        $this->assertNotNull($link->fresh()->revoked_at);
    }

    public function test_the_menu_entry_points_at_the_page_and_keeps_deploy_view(): void
    {
        $admin = $this->fullAdmin();

        $this->actingAs($admin)
            ->get(route('admin.client-config.index'))
            ->assertOk()
            ->assertSee('Install links');

        // The item is declared with the permission its route carries; AdminSidebarTest proves that
        // for every item, this one included.
        $this->actingAs($admin)
            ->get(route('admin.install-shares.index'))
            ->assertOk()
            ->assertSee('aria-current="page"', false);
    }

    public function test_saving_the_generic_settings_editor_cannot_switch_sharing_off(): void
    {
        $this->enable();
        $admin = $this->fullAdmin();

        // The switch is owned by the Install links page: it is neither rendered in the generic
        // editor nor deleted by saving it, which the editor does to every key it does not see.
        $this->actingAs($admin)
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertDontSee(InstallShareLink::SETTING_ENABLED);

        $this->actingAs($admin)
            ->putJson(route('admin.settings.update'), [
                'setting_keys' => ['security.some-key'],
                'setting_values' => ['value'],
            ])
            ->assertOk();

        $this->assertTrue(app(InstallShareService::class)->enabled());
        $this->assertSame(
            '1',
            SystemSetting::query()->where('key', InstallShareLink::SETTING_ENABLED)->value('value'),
        );
    }
}
