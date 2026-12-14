@extends('layouts.plain')
@section('title', 'Link not available')

@section('robots')
    <meta name="robots" content="noindex, nofollow">
@endsection

@section('content')
    {{--
        The single answer an unusable install link gives. It deliberately does not say whether the
        address was never valid, has expired, was revoked or has used up its views: the difference
        would turn the page into an oracle for guessing tokens.
    --}}
    <section class="rd-card" aria-labelledby="link-unavailable">
        <div class="rd-card__body rd-stack rd-stack--md">
            <h1 class="rd-page-header__title" id="link-unavailable">This install link is not available</h1>
            <p class="rd-muted">
                The address may be mistyped, or the link may have expired or been withdrawn. Ask
                the person who sent it for a new one.
            </p>
            <p class="rd-help rd-mb-0">Error 404</p>
        </div>
    </section>
@endsection
