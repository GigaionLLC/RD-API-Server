@extends('layouts.admin')
@section('title', 'Shared address books')

@php($canEdit = auth()->user()?->hasPermission('address_books.edit') ?? false)

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.address-books.index'])
            <p class="rd-page-header__eyebrow">People</p>
            <h1 class="rd-page-header__title">Shared address books</h1>
            <p class="rd-page-header__description">Address books shared between people. A shared book is a peer list several accounts can open, each with the access a collaborator was given.</p>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Address books" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Owner</th>
                        <th>Peers</th>
                        <th>Tags</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($addressBooks as $book)
                    <tr>
                        <td><span class="rd-table__primary">{{ $book->name ?: 'Default' }}</span></td>
                        <td class="rd-muted">{{ $book->user->username ?? '—' }}</td>
                        <td class="rd-muted">{{ $book->peers_count }}</td>
                        <td class="rd-muted">{{ $book->tags_count }}</td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <a href="{{ route('admin.address-books.show', $book) }}" class="rd-btn rd-btn--ghost"><i class="ri-eye-line" aria-hidden="true"></i> View</a>
                                @if ($canEdit)
                                    <form method="POST" action="{{ route('admin.address-books.destroy', $book) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-btn rd-btn--danger"
                                                data-confirm="Delete the “{{ $book->name ?: 'Default' }}” address book?"
                                                data-confirm-title="Delete address book"
                                                data-confirm-action="Delete book"
                                                @if ($book->peers_count > 0) data-confirm-require="{{ $book->name ?: 'Default' }}" @endif
                                                data-confirm-effects="{{ json_encode(array_values(array_filter([
                                                    $book->peers_count === 1 ? 'Its 1 saved peer is deleted with it.' : ($book->peers_count > 1 ? 'Its '.$book->peers_count.' saved peers are deleted with it.' : null),
                                                    $book->tags_count === 1 ? 'Its 1 tag is deleted with it.' : ($book->tags_count > 1 ? 'Its '.$book->tags_count.' tags are deleted with it.' : null),
                                                    'Anyone with access to the book loses it; the devices themselves are not touched.',
                                                ]))) }}"
                                                aria-label="Delete the {{ $book->name ?: 'Default' }} address book" title="Delete address book"><i class="ri-delete-bin-line" aria-hidden="true"></i></button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-contacts-book-2-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No address books yet</p>
                                <p class="rd-empty__body">Every account gets a personal address book the first time its RustDesk client asks for one. Open a book from here to share it with a group of collaborators.</p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $addressBooks])
    </div>
@endsection
