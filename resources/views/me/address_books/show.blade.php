@extends('layouts.me')
@section('title', $addressBook->name)

@php
    $tagNames = $tags->pluck('name')->all();
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-breadcrumb" aria-label="Breadcrumb">{{ \App\Support\MeMenu::trail('me.address-books.index', $addressBook->name) }}</div>
            <p class="rd-page-header__eyebrow">{{ $owned ? 'My book' : 'Shared with me' }}</p>
            <h1 class="rd-page-header__title">{{ $addressBook->name }}</h1>
            <p class="rd-page-header__description">
                {{ $peers->total() }} {{ $peers->total() === 1 ? 'peer' : 'peers' }} and {{ count($tagNames) }}
                {{ count($tagNames) === 1 ? 'tag' : 'tags' }}. Owner: {{ $addressBook->user->username ?? '—' }}.
            </p>
        </div>
        <div class="rd-page-header__actions">
            <span class="rd-badge {{ $canWrite ? 'rd-badge--success' : 'rd-badge--warning' }}">
                <span class="dot"></span> {{ $ruleList[$rule] ?? 'No access' }}
            </span>
        </div>
    </header>

    @if ($books->count() > 1)
        <div class="rd-subnav" aria-label="My address books">
            @foreach ($books as $book)
                <a class="rd-subnav__link"
                   href="{{ route('me.address-books.show', ['addressBook' => $book->id]) }}"
                   @if ($book->id === $addressBook->id) aria-current="page" @endif>
                    {{ $book->name }}
                </a>
            @endforeach
        </div>
    @endif

    @unless ($canWrite)
        <div class="rd-callout rd-callout--warning" role="status">
            <i class="ri-lock-line" aria-hidden="true"></i>
            <div>
                <strong>Read-only book.</strong>
                You may browse these peers, but only the owner (or a collaborator with read/write
                access) can add, edit, or remove them.
            </div>
        </div>
    @endunless

    @if ($errors->peer->any())
        <div class="rd-callout rd-callout--danger" role="alert">
            <i class="ri-error-warning-line" aria-hidden="true"></i>
            <div><strong>Peer not saved.</strong> {{ $errors->peer->first() }}</div>
        </div>
    @endif
    @if ($errors->tag->any())
        <div class="rd-callout rd-callout--danger" role="alert">
            <i class="ri-error-warning-line" aria-hidden="true"></i>
            <div><strong>Tag not saved.</strong> {{ $errors->tag->first() }}</div>
        </div>
    @endif

    <div class="rd-card rd-card--flush">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-contacts-line" aria-hidden="true"></i> Peers</h2>
        </div>

        <div class="rd-table-wrap" role="region" aria-label="Peers" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr><th>Peer</th><th>Alias</th><th>Tags</th><th>Note</th>@if ($canWrite)<th class="rd-table__actions">Actions</th>@endif</tr>
                </thead>
                <tbody>
                @forelse ($peers as $peer)
                    <tr>
                        <td>
                            <span class="rd-code">{{ $peer->rustdesk_id }}</span>
                            <button type="button" class="rd-icon-btn" data-copy-text="{{ $peer->rustdesk_id }}"
                                    aria-label="Copy peer ID {{ $peer->rustdesk_id }}" title="Copy ID">
                                <i class="ri-file-copy-line" aria-hidden="true"></i>
                            </button>
                        </td>
                        <td>{{ $peer->alias ?: '—' }}</td>
                        <td class="rd-muted">{{ implode(', ', (array) ($peer->tags ?? [])) ?: '—' }}</td>
                        <td class="rd-muted">{{ $peer->note ?: '—' }}</td>
                        @if ($canWrite)
                            <td class="rd-table__actions">
                                <details>
                                    <summary class="rd-btn rd-btn--ghost">Edit</summary>
                                    <form method="POST" action="{{ route('me.address-books.peers.update', ['peer' => $peer->id]) }}"
                                          class="rd-stack rd-stack--sm">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="rustdesk_id" value="{{ $peer->rustdesk_id }}">
                                        <div class="rd-field">
                                            <label class="rd-label" for="peer-alias-{{ $peer->id }}">Alias</label>
                                            <input class="rd-input" id="peer-alias-{{ $peer->id }}" name="alias"
                                                   type="text" maxlength="255" value="{{ $peer->alias }}">
                                        </div>
                                        <div class="rd-field">
                                            <label class="rd-label" for="peer-note-{{ $peer->id }}">Note</label>
                                            <input class="rd-input" id="peer-note-{{ $peer->id }}" name="note"
                                                   type="text" maxlength="300" value="{{ $peer->note }}">
                                        </div>
                                        <div class="rd-field">
                                            <label class="rd-label" for="peer-password-{{ $peer->id }}">Connection password</label>
                                            <input class="rd-input" id="peer-password-{{ $peer->id }}" name="password"
                                                   type="password" maxlength="255" autocomplete="new-password"
                                                   placeholder="Leave blank to keep the current one">
                                        </div>
                                        <div class="rd-field">
                                            <span class="rd-label">Tags</span>
                                            @if ($tagNames === [])
                                                <span class="rd-help">Add a tag below to assign it here.</span>
                                            @else
                                                @foreach ($tagNames as $index => $tagName)
                                                    <label class="rd-check-card" for="peer-{{ $peer->id }}-tag-{{ $index }}">
                                                        <input id="peer-{{ $peer->id }}-tag-{{ $index }}"
                                                               type="checkbox" name="tags[]" value="{{ $tagName }}"
                                                               @checked(in_array($tagName, (array) ($peer->tags ?? []), true))>
                                                        <span>{{ $tagName }}</span>
                                                    </label>
                                                @endforeach
                                            @endif
                                        </div>
                                        <div class="rd-actions">
                                            <button type="submit" class="rd-btn rd-btn--primary">
                                                <i class="ri-save-line" aria-hidden="true"></i> Save peer
                                            </button>
                                        </div>
                                    </form>
                                    <form method="POST" action="{{ route('me.address-books.peers.destroy', ['peer' => $peer->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-btn rd-btn--danger"
                                                data-confirm="Remove {{ $peer->rustdesk_id }} from this address book?">
                                            <i class="ri-delete-bin-line" aria-hidden="true"></i> Remove peer
                                        </button>
                                    </form>
                                </details>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canWrite ? 5 : 4 }}">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-contacts-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No peers yet</p>
                                <p class="rd-empty__body">{{ $canWrite ? 'Add one below, or let the RustDesk client sync its own list.' : 'The owner has not added any peers yet.' }}</p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $peers->links('admin.partials.pagination') }}
    </div>

    @if ($canWrite)
        <div class="rd-card">
            <div class="rd-card__header">
                <h2 class="rd-card__title"><i class="ri-user-add-line" aria-hidden="true"></i> Add a peer</h2>
            </div>
            <div class="rd-card__body">
                <form method="POST" action="{{ route('me.address-books.peers.store', ['addressBook' => $addressBook->id]) }}"
                      class="rd-stack rd-stack--md">
                    @csrf
                    <div class="rd-form-grid rd-form-grid--2">
                        <div class="rd-field">
                            <label class="rd-label" for="new-rustdesk-id">RustDesk ID</label>
                            <input class="rd-input rd-input--mono" id="new-rustdesk-id" name="rustdesk_id" type="text"
                                   maxlength="255" required value="{{ old('rustdesk_id') }}">
                            @error('rustdesk_id')<span class="rd-help rd-help--error">{{ $message }}</span>@enderror
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="new-alias">Alias</label>
                            <input class="rd-input" id="new-alias" name="alias" type="text" maxlength="255" value="{{ old('alias') }}">
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="new-note">Note</label>
                            <input class="rd-input" id="new-note" name="note" type="text" maxlength="300" value="{{ old('note') }}">
                        </div>
                        <div class="rd-field">
                            <label class="rd-label" for="new-password">Connection password</label>
                            <input class="rd-input" id="new-password" name="password" type="password" maxlength="255"
                                   autocomplete="new-password">
                        </div>
                    </div>
                    @if ($tagNames !== [])
                        <div class="rd-field">
                            <span class="rd-label">Tags</span>
                            @foreach ($tagNames as $index => $tagName)
                                <label class="rd-check-card" for="new-tag-{{ $index }}">
                                    <input id="new-tag-{{ $index }}" type="checkbox"
                                           name="tags[]" value="{{ $tagName }}"
                                           @checked(in_array($tagName, (array) old('tags', []), true))>
                                    <span>{{ $tagName }}</span>
                                </label>
                            @endforeach
                        </div>
                    @endif
                    <div class="rd-actions">
                        <button type="submit" class="rd-btn rd-btn--primary">
                            <i class="ri-add-line" aria-hidden="true"></i> Add peer
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <div class="rd-card">
        <div class="rd-card__header">
            <h2 class="rd-card__title"><i class="ri-price-tag-3-line" aria-hidden="true"></i> Tags</h2>
        </div>
        <div class="rd-card__body rd-stack rd-stack--md">
            @if ($tags->isEmpty())
                <p class="rd-help">No tags yet. Tags let you group peers in the RustDesk client and carry a colour with them.</p>
            @else
                <div class="rd-stack rd-stack--sm">
                    @foreach ($tags as $tag)
                        <div class="rd-tag-row">
                            <span class="rd-tag__dot" style="--rd-tag-color: {{ \App\Support\TagColor::hexFromArgb($tag->color) }}" aria-hidden="true"></span>
                            <span class="rd-tag__name">{{ $tag->name }}</span>
                            @if ($canWrite)
                                <form method="POST" action="{{ route('me.address-books.tags.update', ['tag' => $tag->id]) }}"
                                      class="rd-actions">
                                    @csrf
                                    @method('PUT')
                                    <label class="rd-sr-only" for="tag-name-{{ $tag->id }}">Tag name</label>
                                    <input class="rd-input" id="tag-name-{{ $tag->id }}" name="name" type="text"
                                           maxlength="255" required value="{{ $tag->name }}">
                                    <label class="rd-sr-only" for="tag-color-{{ $tag->id }}">Tag colour</label>
                                    <input class="rd-input" id="tag-color-{{ $tag->id }}" name="color" type="color"
                                           value="{{ \App\Support\TagColor::hexFromArgb($tag->color) }}">
                                    <button type="submit" class="rd-btn rd-btn--ghost">
                                        <i class="ri-save-line" aria-hidden="true"></i> Save
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('me.address-books.tags.destroy', ['tag' => $tag->id]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="rd-btn rd-btn--danger"
                                            data-confirm="Delete the tag '{{ $tag->name }}'? It is removed from every peer that carries it.">
                                        <i class="ri-delete-bin-line" aria-hidden="true"></i> Delete
                                    </button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($canWrite)
                <form method="POST" action="{{ route('me.address-books.tags.store', ['addressBook' => $addressBook->id]) }}"
                      class="rd-actions">
                    @csrf
                    <div class="rd-field">
                        <label class="rd-label" for="tag-name-new">New tag name</label>
                        <input class="rd-input" id="tag-name-new" name="name" type="text" maxlength="255" required value="{{ old('name') }}">
                    </div>
                    <div class="rd-field">
                        <label class="rd-label" for="tag-color-new">Colour</label>
                        <input class="rd-input" id="tag-color-new" name="color" type="color" value="#1e88e5">
                    </div>
                    <button type="submit" class="rd-btn rd-btn--primary">
                        <i class="ri-add-line" aria-hidden="true"></i> Add tag
                    </button>
                </form>
            @endif
        </div>
    </div>
@endsection
