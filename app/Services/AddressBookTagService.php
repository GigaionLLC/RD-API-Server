<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookPeer;
use App\Models\Tag;
use App\Support\TagColor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Address-book tags, shared by the console manager and the `/me` self-service manager.
 *
 * A tag lives in one book and peers reference it by name in their `tags` array, so renaming or
 * deleting one has to carry through every peer that used it — otherwise a client shows a tag
 * colour for a name that no longer exists, and the "delete tag" action silently leaves the tag
 * text behind. The RustDesk client syncs those arrays verbatim, so the stored shape is the
 * client's, not ours.
 */
final class AddressBookTagService
{
    /**
     * Add a tag to a book. An existing tag with the same name keeps its colour.
     */
    public function create(AddressBook $book, string $name, ?string $color = null): Tag
    {
        return Tag::firstOrCreate(
            ['address_book_id' => $book->id, 'name' => trim($name)],
            ['user_id' => $book->user_id, 'color' => TagColor::argbFromHex($color)],
        );
    }

    /**
     * Rename a tag and rewrite the name inside every peer that referenced it.
     */
    public function rename(Tag $tag, string $name, ?string $color = null): void
    {
        $old = $tag->name;
        $new = trim($name);

        DB::transaction(function () use ($tag, $old, $new, $color): void {
            $tag->forceFill([
                'name' => $new,
                'color' => TagColor::argbFromHex($color),
            ])->save();

            if ($old === $new) {
                return;
            }

            foreach ($this->peersCarrying($tag->address_book_id, $old) as $peer) {
                $tags = (array) ($peer->tags ?? []);
                $peer->tags = array_values(array_map(
                    static fn ($value) => $value === $old ? $new : $value,
                    $tags,
                ));
                $peer->save();
            }
        });
    }

    /**
     * Delete a tag and strip its name from every peer that carried it.
     */
    public function delete(Tag $tag): void
    {
        $name = $tag->name;
        $bookId = $tag->address_book_id;

        DB::transaction(function () use ($tag, $name, $bookId): void {
            foreach ($this->peersCarrying($bookId, $name) as $peer) {
                $tags = (array) ($peer->tags ?? []);
                $kept = array_values(array_diff($tags, [$name]));
                if (count($kept) !== count($tags)) {
                    $peer->tags = $kept;
                    $peer->save();
                }
            }

            $tag->delete();
        });
    }

    /**
     * Peers in the book whose tag array mentions the name.
     *
     * The JSON column cannot be searched portably across collations, and a book holds at most a
     * few thousand peers, so the match runs in PHP over the book's own rows.
     *
     * @return Collection<int, AddressBookPeer>
     */
    private function peersCarrying(int $addressBookId, string $name): Collection
    {
        return AddressBookPeer::query()
            ->where('address_book_id', $addressBookId)
            ->get()
            ->filter(static fn (AddressBookPeer $peer): bool => in_array($name, (array) ($peer->tags ?? []), true))
            ->values();
    }
}
