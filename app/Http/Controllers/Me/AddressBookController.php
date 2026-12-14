<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Models\AddressBook;
use App\Models\AddressBookCollaborator;
use App\Models\AddressBookPeer;
use App\Models\Tag;
use App\Models\User;
use App\Services\AddressBookPeerService;
use App\Services\AddressBookTagService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The account's address books: its personal book plus the shared books other owners have granted
 * it a collaborator rule on.
 *
 * Authorization is the collaborator rule, not a console permission: the owner and full-control
 * collaborators may write, a read-only collaborator sees the same rows but no forms. Peers and
 * tags are the very rows the RustDesk client syncs, so every write goes through the same
 * services the console manager uses.
 */
class AddressBookController extends Controller
{
    public function __construct(
        private readonly AddressBookPeerService $peers,
        private readonly AddressBookTagService $tags,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        // The client creates this on first sync; making sure it exists here means the page never
        // shows an account with "no address book" while its client is using one.
        AddressBook::personalFor($user);

        $books = $this->booksQuery($user)
            ->with('user:id,username')
            ->withCount(['peers', 'tags'])
            ->orderByDesc('is_personal')
            ->orderBy('name')
            ->get()
            ->map(fn (AddressBook $book): array => [
                'book' => $book,
                'rule' => $book->ruleFor($user) ?? 0,
                'owned' => (int) $book->user_id === (int) $user->id,
                'can_write' => $book->canWrite($user),
            ]);

        return view('me.address_books.index', [
            'books' => $books,
            'ruleList' => AddressBookCollaborator::RULES,
        ]);
    }

    /**
     * Every book this account may open: the ones it owns and the shared books it collaborates on.
     *
     * @return Builder<AddressBook>
     */
    private function booksQuery(User $user): Builder
    {
        return AddressBook::query()
            ->where('user_id', $user->id)
            ->orWhere(function ($query) use ($user): void {
                $query->where('is_shared', true)
                    ->whereHas('collaborators', fn ($collaborator) => $collaborator->where('user_id', $user->id));
            });
    }

    /**
     * @return Collection<int, AddressBook>
     */
    private function accessibleBooks(User $user): Collection
    {
        return $this->booksQuery($user)
            ->orderByDesc('is_personal')
            ->orderBy('name')
            ->get(['id', 'name', 'is_personal']);
    }

    public function show(Request $request, string $addressBook): View
    {
        /** @var User $user */
        $user = $request->user();

        $book = $this->resolveBook($user, $addressBook);
        $book->load('user:id,username', 'tags', 'collaborators.user:id,username');

        return view('me.address_books.show', [
            'addressBook' => $book,
            'peers' => $book->peers()->orderBy('rustdesk_id')->paginate(60),
            'tags' => $book->tags()->orderBy('name')->get(),
            'books' => $this->accessibleBooks($user),
            'canWrite' => $book->canWrite($user),
            'rule' => $book->ruleFor($user) ?? 0,
            'ruleList' => AddressBookCollaborator::RULES,
            'owned' => (int) $book->user_id === (int) $user->id,
        ]);
    }

    // --- Peers --------------------------------------------------------------------------

    public function storePeer(Request $request, string $addressBook): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $book = $this->resolveBook($user, $addressBook, write: true);
        $data = $request->validate(AddressBookPeerService::rules());
        $id = trim((string) $data['rustdesk_id']);

        if (AddressBookPeer::existsInBook($book->id, $id)) {
            return $this->backToBook($book)->withErrors(['rustdesk_id' => "ID {$id} already exists in this address book."], 'peer');
        }

        if ($book->isFull()) {
            return $this->backToBook($book)->withErrors([
                'rustdesk_id' => "This address book is full ({$book->effectiveMaxPeers()} max).",
            ], 'peer');
        }

        $peer = $this->peers->make($book, $id, $data);

        try {
            $peer->save();
        } catch (UniqueConstraintViolationException $exception) {
            if (AddressBookPeer::existsInBook($book->id, $id)) {
                return $this->backToBook($book)->withErrors(['rustdesk_id' => "ID {$id} already exists in this address book."], 'peer');
            }

            throw $exception;
        }

        return $this->backToBook($book)->with('status', "Added {$id}.");
    }

    public function updatePeer(Request $request, string $peer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolvePeer($user, $peer, write: true);
        $data = $request->validate(AddressBookPeerService::rules());

        $this->peers->fill($record, $data);
        $record->save();

        return $this->backToBook($record->addressBook)->with('status', "Updated {$record->rustdesk_id}.");
    }

    public function destroyPeer(Request $request, string $peer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolvePeer($user, $peer, write: true);
        $book = $record->addressBook;
        $record->delete();

        return $book instanceof AddressBook
            ? $this->backToBook($book)->with('status', 'Peer removed.')
            : redirect()->route('me.address-books.index')->with('status', 'Peer removed.');
    }

    // --- Tags ---------------------------------------------------------------------------

    public function storeTag(Request $request, string $addressBook): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $book = $this->resolveBook($user, $addressBook, write: true);
        $data = $request->validate($this->tagRules());

        $this->tags->create($book, $data['name'], $data['color'] ?? null);

        return $this->backToBook($book)->with('status', 'Tag added.');
    }

    public function updateTag(Request $request, string $tag): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolveTag($user, $tag);
        $data = $request->validate($this->tagRules());

        $this->tags->rename($record, $data['name'], $data['color'] ?? null);

        return $this->backToBook($record->addressBook)->with('status', 'Tag updated.');
    }

    public function destroyTag(Request $request, string $tag): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $record = $this->resolveTag($user, $tag);
        $book = $record->addressBook;
        $this->tags->delete($record);

        return $book instanceof AddressBook
            ? $this->backToBook($book)->with('status', 'Tag removed.')
            : redirect()->route('me.address-books.index')->with('status', 'Tag removed.');
    }

    // --- Helpers ------------------------------------------------------------------------

    /**
     * The book when this account may read it (404 otherwise), and — for a write — may write to it
     * (403 when it is a read-only collaboration).
     */
    private function resolveBook(User $user, string $id, bool $write = false): AddressBook
    {
        $book = ctype_digit($id) ? AddressBook::find((int) $id) : null;

        if (! $book instanceof AddressBook || ! $book->canRead($user)) {
            abort(404);
        }

        if ($write && ! $book->canWrite($user)) {
            abort(403, 'This address book is shared with you read-only.');
        }

        return $book;
    }

    private function resolvePeer(User $user, string $id, bool $write = false): AddressBookPeer
    {
        $peer = ctype_digit($id) ? AddressBookPeer::with('addressBook')->find((int) $id) : null;

        if (! $peer instanceof AddressBookPeer || $peer->addressBook === null) {
            abort(404);
        }

        $book = $this->resolveBook($user, (string) $peer->address_book_id, $write);

        return $peer->setRelation('addressBook', $book);
    }

    private function resolveTag(User $user, string $id): Tag
    {
        $tag = ctype_digit($id) ? Tag::find((int) $id) : null;

        if (! $tag instanceof Tag) {
            abort(404);
        }

        $book = $this->resolveBook($user, (string) $tag->address_book_id, write: true);

        return $tag->setRelation('addressBook', $book);
    }

    /**
     * @return array<string, mixed>
     */
    private function tagRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:16'],
        ];
    }

    private function backToBook(AddressBook $book): RedirectResponse
    {
        return redirect()->route('me.address-books.show', ['addressBook' => $book->id]);
    }
}
