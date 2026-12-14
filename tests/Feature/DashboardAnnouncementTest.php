<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\DashboardAnnouncement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The dashboard announcement's admin side: it is edited in Settings, and the generic key/value
 * editor (which deletes every row it does not post) must not eat it.
 */
class DashboardAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= tap(User::create([
            'username' => 'announce-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]), static function (User $user): void {
            $user->is_admin = true;
            $user->save();
        });
    }

    public function test_an_administrator_can_post_and_clear_the_announcement(): void
    {
        $this->actingAs($this->admin())
            ->putJson(route('admin.settings.announcement'), [
                'announcement' => "**Planned work**\n\n- 20:00 UTC",
                'level' => 'critical',
            ])
            ->assertOk();

        $current = app(DashboardAnnouncement::class)->current();
        $this->assertSame("**Planned work**\n\n- 20:00 UTC", $current['text']);
        $this->assertSame('critical', $current['level']);
        $this->assertStringContainsString('<strong>Planned work</strong>', (string) $current['html']);

        $this->actingAs($this->admin())
            ->putJson(route('admin.settings.announcement'), ['announcement' => '', 'level' => 'info'])
            ->assertOk();

        $this->assertSame('', app(DashboardAnnouncement::class)->current()['text']);
        $this->assertNull(app(DashboardAnnouncement::class)->current()['html']);
    }

    public function test_the_tone_must_be_one_of_the_known_levels(): void
    {
        $this->actingAs($this->admin())
            ->putJson(route('admin.settings.announcement'), ['announcement' => 'Hi', 'level' => 'shouty'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('level');
    }

    public function test_an_over_long_announcement_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->putJson(route('admin.settings.announcement'), [
                'announcement' => str_repeat('a', DashboardAnnouncement::MAX_LENGTH + 1),
                'level' => 'info',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('announcement');
    }

    public function test_the_generic_settings_editor_does_not_delete_the_announcement(): void
    {
        app(DashboardAnnouncement::class)->save('Keep me', 'warning');

        $this->actingAs($this->admin())
            ->putJson(route('admin.settings.update'), [
                'setting_keys' => ['custom.key'],
                'setting_values' => ['custom-value'],
            ])
            ->assertOk();

        $this->assertSame('Keep me', app(DashboardAnnouncement::class)->current()['text']);
        $this->assertSame('custom-value', SystemSetting::where('key', 'custom.key')->value('value'));
    }

    public function test_the_settings_page_shows_the_current_announcement(): void
    {
        app(DashboardAnnouncement::class)->save('Planned maintenance', 'warning');

        $html = $this->actingAs($this->admin())->get(route('admin.settings.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Dashboard announcement', $html);
        $this->assertStringContainsString('Planned maintenance', $html);
        // Reserved keys are edited in their own section, not in the free-form list.
        $this->assertStringNotContainsString('dashboard.announcement_level', $html);
    }

    public function test_editing_an_announcement_requires_the_settings_edit_permission(): void
    {
        $role = AdminRole::create([
            'name' => 'Announcement viewer', 'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [], 'perms' => ['settings.view'],
        ]);
        $delegate = User::create([
            'username' => 'announce-viewer', 'password' => 'secret12345', 'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);
        $delegate->adminRoles()->attach($role);

        $this->actingAs($delegate)->get(route('admin.settings.index'))->assertOk();
        $this->actingAs($delegate)
            ->putJson(route('admin.settings.announcement'), ['announcement' => 'nope', 'level' => 'info'])
            ->assertForbidden();
    }
}
