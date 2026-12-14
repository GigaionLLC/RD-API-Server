<?php

namespace Tests\Feature;

use App\Models\AdminRole;
use App\Models\User;
use App\Services\SystemInfo;
use App\Support\AdminMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The About page (System group): versions, build shape and migration state.
 *
 * The migration half is the part with teeth: an upgrade whose `php artisan migrate` was never run
 * shows up here as a count, instead of as one confusing error on whatever screen touches the new
 * column first.
 */
class AboutPageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return tap(User::create([
            'username' => 'about-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]), static function (User $user): void {
            $user->is_admin = true;
            $user->save();
        });
    }

    public function test_it_reports_versions_and_a_clean_schema(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.about'))->assertOk()->getContent();

        foreach ([
            'About this server',
            (string) config('app.version'),
            PHP_VERSION,
            app()->version(),
            'Pending migrations',
            'Last migration',
            'Up to date',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        // The last migration name is shown, not just a count.
        $last = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertStringContainsString((string) $last, $html);
    }

    public function test_it_never_prints_the_application_key(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.about'))->assertOk()->getContent();

        $key = (string) config('app.key');
        $this->assertNotSame('', $key);
        $this->assertStringNotContainsString($key, $html);
        $this->assertStringNotContainsString((string) base64_decode(str_starts_with($key, 'base64:') ? substr($key, 7) : $key, true), $html);
    }

    public function test_pending_migrations_are_counted(): void
    {
        // Pretend the last two migrations were never run: the count reads 2 and the page warns.
        DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->limit(2)->delete();

        $schema = app(SystemInfo::class)->schema();

        $this->assertSame(2, $schema['pending']);
        $this->assertGreaterThan(0, $schema['applied']);

        $html = $this->actingAs($this->admin())->get(route('admin.about'))->assertOk()->getContent();
        $this->assertStringContainsString('2 pending', $html);
        $this->assertStringContainsString('php artisan migrate', $html);
    }

    public function test_the_about_page_is_in_the_system_menu(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.about'))->assertOk()->getContent();

        $this->assertStringContainsString(route('admin.about'), $html);
        $this->assertSame('About', AdminMenu::labelFor('admin.about'));
    }

    public function test_viewing_about_requires_the_settings_permission(): void
    {
        $role = AdminRole::create([
            'name' => 'Device viewer', 'type' => AdminRole::TYPE_INDIVIDUAL,
            'scope' => [], 'perms' => ['devices.view'],
        ]);
        $delegate = User::create([
            'username' => 'about-delegate', 'password' => 'secret12345', 'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);
        $delegate->adminRoles()->attach($role);

        // CheckPermission sends a browser flow back with an error rather than a bare 403.
        $this->actingAs($delegate)->get(route('admin.about'))
            ->assertRedirect()
            ->assertSessionHasErrors();
    }
}
