<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Counts beside the device and user list filters.
 *
 * A filter that says "Online" but not how many are online makes an administrator click to find
 * out; the count is a grouped query over the same scope and search as the list, so the number
 * always agrees with what the filter would return.
 */
class AdminFilterCountsTest extends TestCase
{
    use RefreshDatabase;

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= tap(User::create([
            'username' => 'filter-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]), static function (User $user): void {
            $user->is_admin = true;
            $user->save();
        });
    }

    private function device(string $id, string $hostname, bool $online): Device
    {
        return Device::create([
            'rustdesk_id' => $id, 'uuid' => 'uuid-'.$id, 'hostname' => $hostname,
            'is_online' => $online, 'version' => '1.5.3',
            // The sweep marks a device offline unless it carries a live online window.
            'online_until' => $online ? now()->addMinutes(5) : null,
        ]);
    }

    public function test_the_device_status_filter_shows_how_many_devices_each_option_holds(): void
    {
        $this->device('100000001', 'alpha-host', true);
        $this->device('100000002', 'alpha-two', true);
        $this->device('100000003', 'beta-host', false);

        $html = $this->actingAs($this->admin())->get(route('admin.devices.index'))->assertOk()->getContent();

        $this->assertStringContainsString('All statuses (3)', $html);
        $this->assertStringContainsString('Online (2)', $html);
        $this->assertStringContainsString('Offline (1)', $html);
    }

    public function test_the_device_counts_follow_the_current_search(): void
    {
        $this->device('100000001', 'alpha-host', true);
        $this->device('100000002', 'alpha-two', true);
        $this->device('100000003', 'beta-host', false);

        $html = $this->actingAs($this->admin())
            ->get(route('admin.devices.index', ['q' => 'beta']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('All statuses (1)', $html);
        $this->assertStringContainsString('Offline (1)', $html);
        $this->assertStringContainsString('Online (0)', $html);
    }

    public function test_the_user_status_filter_filters_and_counts(): void
    {
        $this->admin();
        User::create(['username' => 'u-active', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        User::create(['username' => 'u-active-two', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL]);
        User::create(['username' => 'u-disabled', 'password' => 'secret12345', 'status' => User::STATUS_DISABLED]);

        $html = $this->actingAs($this->admin())->get(route('admin.users.index'))->assertOk()->getContent();

        $this->assertStringContainsString('All statuses (4)', $html);
        $this->assertStringContainsString('Active (3)', $html);
        $this->assertStringContainsString('Disabled (1)', $html);

        $html = $this->actingAs($this->admin())
            ->get(route('admin.users.index', ['status' => User::STATUS_DISABLED]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('u-disabled', $html);
        $this->assertStringNotContainsString('u-active-two', $html);
    }

    public function test_an_unknown_status_value_is_ignored_instead_of_erroring(): void
    {
        $this->admin();

        $this->actingAs($this->admin())
            ->get(route('admin.users.index', ['status' => 'not-a-status']))
            ->assertOk();

        $this->actingAs($this->admin())
            ->get(route('admin.devices.index', ['status' => 'sideways']))
            ->assertOk();
    }
}
