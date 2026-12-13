<?php

namespace Tests\Feature;

use App\Models\AddressBook;
use App\Models\AddressBookCollaborator;
use App\Models\AddressBookPeer;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Address books in the self-service area: the personal book plus shared books, with the existing
 * collaborator rules (read-only vs read/write) deciding which forms are offered and accepted. The
 * peer and tag writes go through the same services the console manager uses, so the rows the
 * RustDesk client syncs keep their shape.
 */
class MeAddressBookTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name): User
    {
        return User::create([
            'username' => $name,
            'password' => 'secret12345',
            'status' => User::STATUS_NORMAL,
        ]);
    }

    private function book(User $owner, array $overrides = []): AddressBook
    {
        return AddressBook::create(array_merge([
            'user_id' => $owner->id,
            'name' => 'Team book',
        ], $overrides));
    }

    private function sharedWith(AddressBook $book, User $user, int $rule): void
    {
        AddressBookCollaborator::create([
            'address_book_id' => $book->id,
            'user_id' => $user->id,
            'rule' => $rule,
        ]);
    }

    // --- Listing -------------------------------------------------------------------------

    public function test_the_index_lists_the_personal_book_and_shared_books_only(): void
    {
        $user = $this->user('member');
        $other = $this->user('stranger');

        $shared = $this->book($other, ['name' => 'Operations', 'is_shared' => true]);
        $this->sharedWith($shared, $user, AddressBookCollaborator::RULE_READ_WRITE);

        $this->book($other, ['name' => 'Private notes']);

        $response = $this->actingAs($user)->get(route('me.address-books.index'))->assertOk();

        $response->assertSee('My address book');
        $response->assertSee('Operations');
        $response->assertSee('Read / write');
        $response->assertDontSee('Private notes');

        // The personal collection is created on first visit, as the client would create it.
        $this->assertDatabaseHas('address_books', ['user_id' => $user->id, 'is_personal' => true]);
    }

    public function test_shared_book_membership_requires_the_sharing_flag(): void
    {
        $user = $this->user('member');
        $owner = $this->user('owner');

        // A collaborator row on a book that is not shared grants nothing.
        $book = $this->book($owner, ['name' => 'Paused book', 'is_shared' => false]);
        $this->sharedWith($book, $user, AddressBookCollaborator::RULE_FULL);

        $this->actingAs($user)
            ->get(route('me.address-books.index'))
            ->assertOk()
            ->assertDontSee('Paused book');

        $this->get(route('me.address-books.show', ['addressBook' => $book->id]))->assertNotFound();
    }

    // --- Peers ---------------------------------------------------------------------------

    public function test_a_peer_can_be_added_edited_and_removed_in_the_personal_book(): void
    {
        $user = $this->user('member');
        $this->actingAs($user)->get(route('me.address-books.index'))->assertOk();
        $book = AddressBook::personalFor($user);

        $this->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), [
            'rustdesk_id' => '123456789',
            'alias' => 'Build server',
            'note' => 'keep patched',
            'password' => 'peer-secret',
            'tags' => ['work'],
        ])->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        $peer = AddressBookPeer::where('address_book_id', $book->id)->firstOrFail();
        $this->assertSame('Build server', $peer->alias);
        $this->assertSame(['work'], $peer->tags);
        $this->assertSame('peer-secret', $peer->password);

        // Editing the alias without a password keeps the stored one.
        $this->put(route('me.address-books.peers.update', ['peer' => $peer->id]), [
            'rustdesk_id' => '123456789',
            'alias' => 'Build server 2',
            'tags' => ['work', 'ops'],
        ])->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        $peer->refresh();
        $this->assertSame('Build server 2', $peer->alias);
        $this->assertSame(['work', 'ops'], $peer->tags);
        $this->assertSame('peer-secret', $peer->password);

        $this->delete(route('me.address-books.peers.destroy', ['peer' => $peer->id]))
            ->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        $this->assertDatabaseMissing('address_book_peers', ['id' => $peer->id]);
    }

    public function test_a_duplicate_peer_id_is_refused(): void
    {
        $user = $this->user('member');
        $book = $this->book($user, ['name' => 'Mine', 'is_personal' => true]);
        AddressBookPeer::create(['address_book_id' => $book->id, 'user_id' => $user->id, 'rustdesk_id' => '123']);

        $this->actingAs($user)
            ->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), ['rustdesk_id' => '123'])
            ->assertSessionHasErrors('rustdesk_id', null, 'peer');

        $this->assertSame(1, AddressBookPeer::where('address_book_id', $book->id)->count());
    }

    public function test_the_per_book_peer_cap_is_enforced(): void
    {
        $user = $this->user('member');
        $book = $this->book($user, ['name' => 'Small', 'is_personal' => true, 'max_peers' => 1]);
        AddressBookPeer::create(['address_book_id' => $book->id, 'user_id' => $user->id, 'rustdesk_id' => '123']);

        $this->actingAs($user)
            ->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), ['rustdesk_id' => '456'])
            ->assertSessionHasErrors('rustdesk_id', null, 'peer');

        $this->assertSame(1, AddressBookPeer::where('address_book_id', $book->id)->count());
    }

    public function test_a_read_write_collaborator_can_add_a_peer(): void
    {
        $user = $this->user('member');
        $owner = $this->user('owner');
        $book = $this->book($owner, ['name' => 'Team', 'is_shared' => true]);
        $this->sharedWith($book, $user, AddressBookCollaborator::RULE_READ_WRITE);

        $this->actingAs($user)
            ->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), [
                'rustdesk_id' => '987654321',
                'alias' => 'From collaborator',
            ])
            ->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        // The row belongs to the book's owner, which is what the client expects.
        $this->assertDatabaseHas('address_book_peers', [
            'address_book_id' => $book->id,
            'user_id' => $owner->id,
            'rustdesk_id' => '987654321',
        ]);
    }

    public function test_a_read_only_book_offers_no_forms(): void
    {
        $user = $this->user('member');
        $owner = $this->user('owner');
        $book = $this->book($owner, ['name' => 'Read only', 'is_shared' => true]);
        $this->sharedWith($book, $user, AddressBookCollaborator::RULE_READ);
        AddressBookPeer::create([
            'address_book_id' => $book->id, 'user_id' => $owner->id, 'rustdesk_id' => '555', 'alias' => 'Visible peer',
        ]);

        $response = $this->actingAs($user)
            ->get(route('me.address-books.show', ['addressBook' => $book->id]))
            ->assertOk();

        $response->assertSee('Visible peer');
        $response->assertSee('Read-only book');
        $response->assertDontSee(route('me.address-books.peers.store', ['addressBook' => $book->id]), false);
        $response->assertDontSee(route('me.address-books.tags.store', ['addressBook' => $book->id]), false);
    }

    // --- Tags ----------------------------------------------------------------------------

    public function test_a_tag_rename_carries_through_every_peer_and_a_delete_strips_it(): void
    {
        $user = $this->user('member');
        $book = $this->book($user, ['name' => 'Mine', 'is_personal' => true]);
        $peer = AddressBookPeer::create([
            'address_book_id' => $book->id, 'user_id' => $user->id, 'rustdesk_id' => '123',
            'tags' => ['work', 'keep'],
        ]);

        $this->actingAs($user)
            ->post(route('me.address-books.tags.store', ['addressBook' => $book->id]), ['name' => 'work', 'color' => '#ff0000'])
            ->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        $tag = Tag::where('address_book_id', $book->id)->where('name', 'work')->firstOrFail();
        $this->assertSame((string) (0xFF000000 | 0xFF0000), (string) $tag->color);

        $this->put(route('me.address-books.tags.update', ['tag' => $tag->id]), ['name' => 'office', 'color' => '#00ff00'])
            ->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        $this->assertSame(['office', 'keep'], $peer->fresh()->tags);

        $this->delete(route('me.address-books.tags.destroy', ['tag' => $tag->id]))
            ->assertRedirect(route('me.address-books.show', ['addressBook' => $book->id]));

        $this->assertSame(['keep'], $peer->fresh()->tags);
        $this->assertDatabaseMissing('tags', ['id' => $tag->id]);
    }

    public function test_tags_can_be_added_to_a_read_write_shared_book_but_not_a_read_only_one(): void
    {
        $user = $this->user('member');
        $owner = $this->user('owner');

        $writable = $this->book($owner, ['name' => 'Writable', 'is_shared' => true]);
        $this->sharedWith($writable, $user, AddressBookCollaborator::RULE_READ_WRITE);
        $readOnly = $this->book($owner, ['name' => 'Locked', 'is_shared' => true]);
        $this->sharedWith($readOnly, $user, AddressBookCollaborator::RULE_READ);

        $this->actingAs($user)
            ->post(route('me.address-books.tags.store', ['addressBook' => $writable->id]), ['name' => 'team'])
            ->assertRedirect(route('me.address-books.show', ['addressBook' => $writable->id]));

        $this->assertDatabaseHas('tags', ['address_book_id' => $writable->id, 'name' => 'team']);

        $this->post(route('me.address-books.tags.store', ['addressBook' => $readOnly->id]), ['name' => 'nope'])
            ->assertForbidden();

        $this->assertDatabaseMissing('tags', ['address_book_id' => $readOnly->id, 'name' => 'nope']);
    }

    public function test_a_tag_must_have_a_name(): void
    {
        $user = $this->user('member');
        $book = $this->book($user, ['name' => 'Mine', 'is_personal' => true]);

        $this->actingAs($user)
            ->post(route('me.address-books.tags.store', ['addressBook' => $book->id]), ['name' => ''])
            ->assertSessionHasErrors('name');

        $this->assertSame(0, Tag::where('address_book_id', $book->id)->count());
    }

    // --- CSRF ---------------------------------------------------------------------------

    public function test_an_address_book_write_rejects_a_missing_csrf_token(): void
    {
        $user = $this->user('member');
        $book = $this->book($user, ['name' => 'Mine', 'is_personal' => true]);

        $this->app->instance('env', 'local');

        try {
            $this->actingAs($user)
                ->withSession(['_token' => 'expected-token'])
                ->post(route('me.address-books.peers.store', ['addressBook' => $book->id]), ['rustdesk_id' => '123'])
                ->assertStatus(419);
        } finally {
            $this->app->instance('env', 'testing');
        }

        $this->assertSame(0, AddressBookPeer::where('address_book_id', $book->id)->count());
    }
}
