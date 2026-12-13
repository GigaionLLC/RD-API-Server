<?php

namespace Tests\Feature;

use App\Models\AddressBook;
use App\Models\AddressBookCollaborator;
use App\Models\AddressBookPeer;
use App\Models\AuthToken;
use App\Models\Device;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The `/me` area's outer boundary: who may sign in to it, where each sign-in lands, and that no
 * `/me` route lets one account reach another account's records.
 *
 * The sweep at the end is deliberately data-driven over the registered route table: adding a
 * `/me` route without classifying it fails the test instead of quietly shipping an unscoped
 * endpoint.
 */
class MeAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, array $overrides = []): User
    {
        return User::create(array_merge([
            'username' => $name,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ], $overrides));
    }

    private function token(User $user, string $name = 'client'): AuthToken
    {
        return AuthToken::create([
            'user_id' => $user->id,
            'credential_version' => max(1, (int) $user->credential_version),
            'rustdesk_id' => '123456789',
            'device_name' => $name,
            'token' => 'token-'.$name,
            'status' => AuthToken::STATUS_ACTIVE,
            'last_used_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
    }

    // --- Sign-in routing ----------------------------------------------------------------

    public function test_a_client_account_signs_in_and_lands_on_its_own_area(): void
    {
        $this->user('client');

        $this->post('/admin/login', ['username' => 'client', 'password' => 'secret12345'])
            ->assertRedirect(route('me.index'));

        $this->assertAuthenticated();
        $this->get('/me')->assertOk()->assertSee('Profile &amp; security', false);
    }

    public function test_an_administrator_still_lands_on_the_console(): void
    {
        $this->user('boss', ['is_admin' => true]);

        $this->post('/admin/login', ['username' => 'boss', 'password' => 'secret12345'])
            ->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticated();
    }

    public function test_a_non_administrator_never_reaches_the_console(): void
    {
        $this->user('client');

        $this->actingAs(User::where('username', 'client')->firstOrFail())
            ->get('/admin/devices')
            ->assertRedirect(route('admin.login'));

        $this->assertGuest();
    }

    public function test_the_login_page_sends_a_signed_in_client_account_to_its_area(): void
    {
        $client = $this->user('client');

        $this->actingAs($client)
            ->get('/admin/login')
            ->assertRedirect(route('me.index'));
    }

    public function test_guests_are_sent_to_the_shared_sign_in_page(): void
    {
        $this->get('/me')->assertRedirect('/admin/login');
    }

    public function test_the_root_sends_a_signed_in_client_account_to_its_area(): void
    {
        $this->actingAs($this->user('client'))
            ->get('/')
            ->assertRedirect(route('me.index'));
    }

    public function test_the_root_still_sends_an_administrator_to_the_console(): void
    {
        $this->actingAs($this->user('boss', ['is_admin' => true]))
            ->get('/')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_a_disabled_account_cannot_use_the_area(): void
    {
        $client = $this->user('client');

        $this->actingAs($client);
        $client->forceFill(['status' => User::STATUS_DISABLED])->save();

        $this->get('/me')->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    // --- Cross-account access -----------------------------------------------------------

    public function test_another_accounts_records_are_never_reachable(): void
    {
        $owner = $this->user('owner');
        $intruder = $this->user('intruder');

        $device = Device::create([
            'rustdesk_id' => '111222333', 'uuid' => 'u-owner', 'user_id' => $owner->id,
            'alias' => 'Owner laptop', 'hostname' => 'owner-host',
        ]);
        $book = AddressBook::create(['user_id' => $owner->id, 'name' => 'Owner private', 'is_personal' => true]);
        $peer = AddressBookPeer::create([
            'address_book_id' => $book->id, 'user_id' => $owner->id, 'rustdesk_id' => '444555666',
            'alias' => 'Owner peer',
        ]);
        $tag = Tag::create(['address_book_id' => $book->id, 'user_id' => $owner->id, 'name' => 'owner-tag']);
        $token = $this->token($owner, 'owner-client');

        DB::table('sessions')->insert([
            'id' => 'ownersessionid0123456789', 'user_id' => $owner->id,
            'ip_address' => '192.0.2.10', 'user_agent' => 'Owner browser',
            'payload' => 'x', 'last_activity' => now()->getTimestamp(),
        ]);
        config(['session.driver' => 'database']);

        $this->actingAs($intruder);

        // Listing pages render, but never the other account's rows.
        $this->get(route('me.index'))->assertOk()->assertDontSee('owner-host');
        $this->get(route('me.devices.index'))->assertOk()->assertDontSee('111222333');
        $this->get(route('me.sessions.index'))->assertOk()->assertDontSee('owner-client');
        $this->get(route('me.address-books.index'))->assertOk()->assertDontSee('Owner private');

        // A book that belongs to somebody else does not exist for this account.
        $this->get(route('me.address-books.show', ['addressBook' => $book->id]))->assertNotFound();

        // ... and neither do its peers or tags.
        $this->put(route('me.address-books.peers.update', ['peer' => $peer->id]), ['rustdesk_id' => '444555666', 'alias' => 'stolen'])
            ->assertNotFound();
        $this->delete(route('me.address-books.peers.destroy', ['peer' => $peer->id]))->assertNotFound();
        $this->put(route('me.address-books.tags.update', ['tag' => $tag->id]), ['name' => 'stolen'])->assertNotFound();
        $this->delete(route('me.address-books.tags.destroy', ['tag' => $tag->id]))->assertNotFound();
        $this->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), ['rustdesk_id' => '999'])
            ->assertNotFound();
        $this->post(route('me.address-books.tags.store', ['addressBook' => $book->id]), ['name' => 'stolen'])
            ->assertNotFound();

        // The device rename is a redirect with a warning, and nothing is written.
        $this->put(route('me.devices.update', ['device' => $device->id]), ['alias' => 'stolen'])->assertRedirect();
        $this->assertSame('Owner laptop', $device->fresh()->alias);

        // Tokens and browser sessions of another account are not revocable.
        $this->delete(route('me.sessions.client.destroy', ['token' => $token->id]))->assertRedirect();
        $this->assertSame(AuthToken::STATUS_ACTIVE, $token->fresh()->status);
        $this->delete(route('me.sessions.console.destroy', ['session' => 'ownersessionid0123456789']))->assertRedirect();
        $this->assertTrue(DB::table('sessions')->where('id', 'ownersessionid0123456789')->exists());

        // Nothing the intruder tried changed the owner's data.
        $this->assertSame('Owner peer', $peer->fresh()->alias);
        $this->assertSame('owner-tag', $tag->fresh()->name);
        $this->assertSame(1, AddressBookPeer::where('address_book_id', $book->id)->count());
        $this->assertSame(0, Tag::where('address_book_id', $book->id)->where('name', '!=', 'owner-tag')->count());
    }

    public function test_a_read_only_collaborator_cannot_write(): void
    {
        $owner = $this->user('owner');
        $reader = $this->user('reader');

        $book = AddressBook::create(['user_id' => $owner->id, 'name' => 'Team book', 'is_shared' => true]);
        AddressBookCollaborator::create([
            'address_book_id' => $book->id, 'user_id' => $reader->id,
            'rule' => AddressBookCollaborator::RULE_READ,
        ]);
        $peer = AddressBookPeer::create([
            'address_book_id' => $book->id, 'user_id' => $owner->id, 'rustdesk_id' => '777888999',
        ]);

        $this->actingAs($reader);

        $this->get(route('me.address-books.show', ['addressBook' => $book->id]))->assertOk();

        $this->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), ['rustdesk_id' => '123123123'])
            ->assertForbidden();
        $this->put(route('me.address-books.peers.update', ['peer' => $peer->id]), ['rustdesk_id' => '777888999', 'alias' => 'nope'])
            ->assertForbidden();
        $this->delete(route('me.address-books.peers.destroy', ['peer' => $peer->id]))->assertForbidden();
        $this->post(route('me.address-books.tags.store', ['addressBook' => $book->id]), ['name' => 'nope'])
            ->assertForbidden();

        $this->assertNull($peer->fresh()->alias);
    }

    /**
     * Every registered `/me` route is either covered by the cross-account sweep above or listed
     * here as an account-self route that takes no resource identifier.
     */
    public function test_the_install_link_appears_only_when_that_page_exists(): void
    {
        $user = $this->user('client');
        $this->actingAs($user);

        $this->get(route('me.index'))->assertOk()->assertDontSee('Install the client');

        // Another component may ship the install page later; the menu picks it up when it does.
        Route::get('/me/install', static fn (): string => 'install')->name('me.install');
        Route::getRoutes()->refreshNameLookups();

        $this->get(route('me.index'))->assertOk()->assertSee('Install the client');
    }

    /**
     * Every registered `/me` route is either covered by the cross-account sweep or listed as an
     * account-self route that takes no resource identifier.
     */
    public function test_every_self_service_route_is_classified(): void
    {
        $swept = [
            'me.address-books.show',
            'me.address-books.peers.store',
            'me.address-books.peers.update',
            'me.address-books.peers.destroy',
            'me.address-books.tags.store',
            'me.address-books.tags.update',
            'me.address-books.tags.destroy',
            'me.devices.update',
            'me.sessions.client.destroy',
            'me.sessions.console.destroy',
        ];

        $selfOnly = [
            'me.index',
            'me.password.update',
            'me.devices.index',
            'me.sessions.index',
            'me.sessions.client.destroy-all',
            'me.sessions.console.destroy-others',
            'me.address-books.index',
            'me.logout',
            'me.two-factor.show',
            'me.two-factor.enable',
            'me.two-factor.confirm',
            'me.two-factor.cancel',
            'me.two-factor.reauthenticate',
            'me.two-factor.disable',
        ];

        $registered = [];
        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (is_string($name) && str_starts_with($name, 'me.')) {
                $registered[] = $name;
            }
        }

        sort($registered);
        $classified = array_values(array_unique([...$swept, ...$selfOnly]));
        sort($classified);

        $this->assertSame($classified, $registered, 'A /me route is missing from the IDOR sweep classification.');
    }
}
