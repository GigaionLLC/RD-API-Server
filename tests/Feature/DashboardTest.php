<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Support\DashboardAnnouncement;
use App\Support\SchedulerHeartbeat;
use App\Support\SignInFailures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The dashboard's operability half: the failed-sign-in tile, the server-health card and the
 * operator's announcement.
 *
 * Each of the three exists because its absence is invisible: nobody notices a missing alert, a
 * cron that never ran, or an announcement that was silently dropped by the wrong renderer.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private ?User $admin = null;

    private function admin(): User
    {
        // Memoised: two requests in one test must not try to create the same account twice.
        return $this->admin ??= tap(User::create([
            'username' => 'dashboard-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]), static function (User $user): void {
            $user->is_admin = true;
            $user->save();
        });
    }

    public function test_the_dashboard_counts_failed_sign_ins_in_the_last_day(): void
    {
        // Nothing recorded yet: the tile exists and reads zero rather than disappearing.
        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Failed sign-ins (24h)', $html);

        // Timestamps are set through the query builder: created_at is not a fillable attribute.
        // `status` is what the attempt log records (App\Services\LoginAttemptRecorder).
        DB::table('login_logs')->insert([
            ['type' => 'login', 'status' => 'failure', 'client' => 'webadmin', 'method' => 'password', 'username' => 'someone', 'ip' => '192.0.2.10', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()],
            // Older than the window, and a success: neither may be counted.
            ['type' => 'login', 'status' => 'failure', 'client' => 'webadmin', 'method' => 'password', 'username' => 'someone', 'ip' => '192.0.2.11', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)],
            ['type' => 'login', 'status' => 'success', 'client' => 'webadmin', 'method' => 'password', 'username' => 'someone', 'ip' => '192.0.2.12', 'created_at' => now()->subMinutes(5), 'updated_at' => now()->subMinutes(5)],
        ]);

        $this->assertSame(1, app(SignInFailures::class)->countSince(now()->subDay()));

        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Failed sign-ins (24h)', $html);
    }

    public function test_the_health_card_reports_every_component_and_says_when_the_scheduler_is_silent(): void
    {
        Cache::forget(SchedulerHeartbeat::CACHE_KEY);

        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();

        foreach (['Server health', 'Database', 'Scheduler', 'Queue', 'Mail', 'RustDesk connection'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        // No heartbeat recorded: the card says so and explains the cron, instead of showing green.
        $this->assertStringContainsString('No run recorded', $html);
        $this->assertStringContainsString('schedule:run', $html);

        app(SchedulerHeartbeat::class)->record();

        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('No run recorded', $html);
        $this->assertStringContainsString('Last run', $html);
    }

    public function test_the_health_card_never_prints_a_configured_secret(): void
    {
        config([
            'rustdesk.id_server' => 'id.example.com:21116',
            'rustdesk.relay_server' => 'relay.example.com:21117',
            'rustdesk.api_server' => 'https://console.example.com',
            'mail.default' => 'smtp',
            'mail.from.address' => 'noreply@example.com',
            'mail.mailers.smtp.password' => 'smtp-super-secret',
        ]);

        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('id.example.com:21116', $html);
        $this->assertStringNotContainsString('smtp-super-secret', $html);
    }

    public function test_an_announcement_is_rendered_as_safe_markdown(): void
    {
        app(DashboardAnnouncement::class)->save(
            "**Maintenance** tonight.\n\n- sessions drop\n\n<script>alert(1)</script>[click](javascript:alert(1))",
            'warning',
        );

        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('<strong>Maintenance</strong>', $html);
        $this->assertStringContainsString('sessions drop', $html);
        // Raw HTML is stripped, not escaped into visible text and not executed.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        // The unsafe link is refused, so the scheme never reaches the page as a link target.
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringContainsString('rd-callout--warning', $html);
    }

    public function test_an_empty_announcement_renders_nothing(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('rd-announcement', $html);
    }

    public function test_an_unknown_announcement_level_falls_back_to_information(): void
    {
        SystemSetting::updateOrCreate(['key' => DashboardAnnouncement::KEY_TEXT], ['value' => 'Hello']);
        SystemSetting::updateOrCreate(['key' => DashboardAnnouncement::KEY_LEVEL], ['value' => 'explosive']);

        $html = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Hello', $html);
        $this->assertStringContainsString('rd-callout--info', $html);
        $this->assertStringNotContainsString('explosive', $html);
    }

    public function test_a_delegate_without_the_permission_cannot_open_the_dashboard(): void
    {
        $user = User::create([
            'username' => 'no-dashboard', 'password' => 'secret12345', 'is_admin' => false,
            'status' => User::STATUS_NORMAL,
        ]);

        // EnsureAdmin sends a non-administrator back to the login page with an error.
        $this->actingAs($user)->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHasErrors();
    }
}
