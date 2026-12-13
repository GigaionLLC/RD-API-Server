<?php

namespace App\Services;

use App\Models\AddressBook;
use App\Models\AddressBookPeer;

/**
 * Peer input shared by the console address-book manager and the `/me` self-service manager.
 *
 * Both screens write the same rows the RustDesk client syncs, so the field list, the lengths and
 * the "only replace the password when one was supplied" rule live here once. The stored shape is
 * the client's (`tags` as a JSON array, `password` encrypted at rest), not ours.
 */
final class AddressBookPeerService
{
    /**
     * Validation rules for one peer, matching the console manager's form.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'rustdesk_id' => ['required', 'string', 'max:255'],
            'alias' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:300'],
            'password' => ['nullable', 'string', 'max:255'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:255'],
        ];
    }

    /**
     * Apply the editable fields to a peer. The password is only touched when a value is
     * supplied, so editing other fields never clears it.
     *
     * @param  array<string, mixed>  $data
     */
    public function fill(AddressBookPeer $peer, array $data): void
    {
        $peer->fill([
            'alias' => ($data['alias'] ?? null) === null ? null : (string) $data['alias'],
            'note' => ($data['note'] ?? null) === null ? null : (string) $data['note'],
            'tags' => array_values((array) ($data['tags'] ?? [])),
        ]);

        if (($data['password'] ?? '') !== '') {
            $peer->password = (string) $data['password'];
        }
    }

    /**
     * Build (but do not save) a new peer row for a book.
     *
     * @param  array<string, mixed>  $data
     */
    public function make(AddressBook $book, string $rustdeskId, array $data): AddressBookPeer
    {
        $peer = new AddressBookPeer([
            'address_book_id' => $book->id,
            'user_id' => $book->user_id,
            'rustdesk_id' => $rustdeskId,
        ]);

        $this->fill($peer, $data);

        return $peer;
    }
}
