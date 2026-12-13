<?php

namespace Tests\Feature;

use App\Models\AddressBook;
use App\Models\AddressBookPeer;
use App\Models\AdminRole;
use App\Models\Device;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The user detail page's "owned records" card: what this account owns, with counts and links.
 *
 * The counts are what an administrator checks before deleting an account; the links are how they
 * get to a device without retyping its ID into a search box.
 */
class UserOwnedRecordsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return tap(User::create([
            'username' => 'owned-admin', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]), static function (User $user): void {
            $user->is_admin = true;
            $user->save();
        });
    }

    private function device(User $owner, string $id, bool $online): Device
    {
        return Device::create([
            'rustdesk_id' => $id, 'uuid' => 'uuid-'.$id, 'hostname' => 'host-'.$id,
            'user_id' => $owner->id, 'is_online' => $online, 'version' => '1.5.3',
            // A device with no online window is swept offline (App\Services\DeviceOnlineStatus).
            'online_until' => $online ? now()->addMinutes(5) : null,
        ]);
    }

    public function test_the_edit_page_lists_the_users_devices_and_address_books_with_counts(): void
    {
        $owner = User::create([
            'username' => 'device-owner', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);
        $online = $this->device($owner, '123456789', true);
        $offline = $this->device($owner, '987654321', false);
        // A device owned by somebody else must not appear in this account's list.
        $other = User::create([
            'username' => 'someone-else', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);
        $this->device($other, '555555555', true);

        $book = AddressBook::create(['user_id' => $owner->id, 'name' => 'Shared book', 'is_shared' => true]);
        AddressBookPeer::create([
            'address_book_id' => $book->id, 'rustdesk_id' => '111111111', 'alias' => 'peer one',
        ]);
        AddressBookPeer::create([
            'address_book_id' => $book->id, 'rustdesk_id' => '222222222', 'alias' => 'peer two',
        ]);

        $html = $this->actingAs($this->admin())
            ->get(route('admin.users.edit', $owner))
            ->assertOk()
            ->getContent();

        // Counts.
        $this->assertStringContainsString('Owned records', $html);
        $this->assertMatchesRegularExpression('/Devices\s*<span class="rd-badge rd-badge--muted">2<\/span>/', $html);
        $this->assertMatchesRegularExpression('/Address books\s*<span class="rd-badge rd-badge--muted">1<\/span>/', $html);
        $this->assertStringContainsString('2 peers', $html);

        // Links to the records themselves, and only this account's.
        $this->assertStringContainsString(route('admin.devices.edit', $online), $html);
        $this->assertStringContainsString(route('admin.devices.edit', $offline), $html);
        $this->assertStringNotContainsString('555555555', $html);
        $this->assertStringContainsString(route('admin.address-books.show', $book), $html);
        $this->assertStringContainsString('Shared book', $html);
    }

    public function test_a_manager_without_device_permission_is_told_so_instead_of_seeing_an_empty_list(): void
    {
        $team = Group::create(['name' => 'People team', 'type' => Group::TYPE_DEFAULT]);
        $role = AdminRole::create([
            'name' => 'People manager', 'type' => AdminRole::TYPE_GROUP,
            'scope' => [$team->id], 'perms' => ['users.view', 'users.edit'],
        ]);
        $manager = User::create([
            'username' => 'people-manager', 'password' => 'secret12345', 'is_admin' => false,
            'status' => User::STATUS_NORMAL, 'group_id' => $team->id,
        ]);
        $manager->adminRoles()->attach($role);

        $owner = User::create([
            'username' => 'has-devices', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
            'group_id' => $team->id,
        ]);
        $this->device($owner, '333333333', true);

        $html = $this->actingAs($manager)
            ->get(route('admin.users.edit', $owner))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('You do not have permission to see this account', $html);
        $this->assertStringNotContainsString('333333333', $html);
    }

    public function test_the_list_is_a_preview_and_says_when_it_is_truncated(): void
    {
        $owner = User::create([
            'username' => 'many-devices', 'password' => 'secret12345', 'status' => User::STATUS_NORMAL,
        ]);

        for ($i = 1; $i <= 10; $i++) {
            $this->device($owner, '90000000'.$i, true);
        }

        $html = $this->actingAs($this->admin())
            ->get(route('admin.users.edit', $owner))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Showing 8 of 10', $html);
    }
}
