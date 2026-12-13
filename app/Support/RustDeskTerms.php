<?php

namespace App\Support;

/**
 * The RustDesk vocabulary an operator has to hold in their head to configure a deployment, in
 * one sentence each.
 *
 * The same six words appear on several pages — an install command, a setup step, a policy
 * editor — and they were previously explained nowhere, or explained differently on each page. A
 * glossary that lives in the Blade would drift the first time a page was reworded, so the
 * sentences live here and the pages render them.
 */
final class RustDeskTerms
{
    /**
     * Term => one plain sentence. Keys are the words as a page shows them.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return [
            'ID server' => 'The rendezvous server (hbbs) that hands out IDs and lets two clients find each other. Clients must be told its address to register here at all.',
            'Relay server' => 'The server (hbbr) that carries a session when the two machines cannot reach each other directly. Leave it empty when the ID server also relays.',
            'Public key' => 'The ID server\'s public key. Clients use it to check they are talking to your server and not to an impersonator; without it, a client cannot trust the address it was given.',
            'API server' => 'This application. Clients send heartbeats, address books and sign-ins here, and receive their device policy from it.',
            'Device policy' => 'The set of RustDesk client options this server pushes to a device. RustDesk calls it a strategy; the client shows the same options under its own Settings.',
            'Address book' => 'The peer list a client shows on its home screen. A book can belong to one person or be shared with a group.',
        ];
    }

    /**
     * One sentence for a single term, or an empty string when the term is not in the list.
     */
    public static function explanation(string $term): string
    {
        return self::all()[$term] ?? '';
    }
}
