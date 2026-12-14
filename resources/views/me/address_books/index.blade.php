@extends('layouts.me')
@section('title', 'My address books')

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            <div class="rd-breadcrumb" aria-label="Breadcrumb">{{ \App\Support\MeMenu::trail('me.address-books.index') }}</div>
            <p class="rd-page-header__eyebrow">Account</p>
            <h1 class="rd-page-header__title">My address books</h1>
            <p class="rd-page-header__description">Your personal book and the shared books other people granted you access to. The RustDesk client syncs exactly these peers and tags.</p>
        </div>
    </header>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Address books" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr><th>Book</th><th>Owner</th><th>Access</th><th>Peers</th><th>Tags</th><th class="rd-table__actions">Open</th></tr>
                </thead>
                <tbody>
                @forelse ($books as $row)
                    @php $book = $row['book']; @endphp
                    <tr>
                        <td>
                            <span class="rd-table__primary">{{ $book->name }}</span>
                            @if ($book->is_personal)
                                <span class="rd-badge rd-badge--info"><span class="dot"></span> Personal</span>
                            @elseif ($book->is_shared)
                                <span class="rd-badge rd-badge--muted"><span class="dot"></span> Shared</span>
                            @endif
                            @if ($book->note)
                                <span class="rd-muted">{{ $book->note }}</span>
                            @endif
                        </td>
                        <td class="rd-muted">{{ $book->user->username ?? '—' }}</td>
                        <td>
                            <span class="rd-badge {{ $row['can_write'] ? 'rd-badge--success' : 'rd-badge--warning' }}">
                                <span class="dot"></span> {{ $ruleList[$row['rule']] ?? 'No access' }}
                            </span>
                        </td>
                        <td class="rd-muted">{{ $book->peers_count }}</td>
                        <td class="rd-muted">{{ $book->tags_count }}</td>
                        <td class="rd-table__actions">
                            <a class="rd-btn rd-btn--ghost" href="{{ route('me.address-books.show', ['addressBook' => $book->id]) }}">
                                <i class="ri-arrow-right-line" aria-hidden="true"></i> Open
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-contacts-book-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No address books</p>
                                <p class="rd-empty__body">Your personal book is created the first time the RustDesk client syncs, and shared books appear once somebody grants you access.</p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
