@extends('layouts.admin')
@section('title', 'Server logs')

@section('content')
    @include('admin.partials.flash')

    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.logs.index'])
                <p class="rd-page-header__eyebrow">System</p>
                <h1 class="rd-page-header__title">Server logs</h1>
                <p class="rd-page-header__description">
                    The tail of the application log. Tokens, passwords, keys, Authorization headers
                    and query strings are masked before anything reaches this page, including the
                    download — so what you read here is already safe to paste into an issue.
                </p>
            </div>
            @if ($current !== null)
                <div class="rd-page-header__actions">
                    <a class="rd-btn rd-btn--ghost" href="{{ route('admin.logs.index', request()->query()) }}">
                        <i class="ri-refresh-line" aria-hidden="true"></i> Refresh
                    </a>
                    <a class="rd-btn rd-btn--primary" href="{{ route('admin.logs.download', request()->query()) }}">
                        <i class="ri-download-2-line" aria-hidden="true"></i> Download
                    </a>
                </div>
            @endif
        </header>

        <section class="rd-card rd-card--flush" aria-labelledby="log-filter-title">
            <h2 class="visually-hidden" id="log-filter-title">Log file and filters</h2>
            <form method="GET" action="{{ route('admin.logs.index') }}" class="rd-toolbar">
                <div class="rd-toolbar__group rd-grow rd-actions--wrap">
                    @if (count($files) > 1)
                        <label class="visually-hidden" for="logFile">Log file</label>
                        <select class="rd-select rd-toolbar__control" id="logFile" name="file">
                            @foreach ($files as $file)
                                <option value="{{ $file['name'] }}" @selected($file['name'] === $current)>
                                    {{ $file['name'] }} — {{ number_format($file['size'] / 1024, 0) }} KB
                                </option>
                            @endforeach
                        </select>
                    @elseif ($current !== null)
                        <input type="hidden" name="file" value="{{ $current }}">
                    @endif

                    <label class="visually-hidden" for="logLevel">Level</label>
                    <select class="rd-select rd-toolbar__control" id="logLevel" name="level">
                        <option value="all" @selected($level === null)>All levels</option>
                        @foreach ($levels as $option)
                            <option value="{{ $option }}" @selected($level === $option)>{{ strtoupper($option) }}</option>
                        @endforeach
                    </select>

                    <label class="visually-hidden" for="logLines">Lines</label>
                    <select class="rd-select rd-toolbar__control" id="logLines" name="lines">
                        @foreach ($lineChoices as $choice)
                            <option value="{{ $choice }}" @selected($lines === $choice)>Last {{ $choice }} lines</option>
                        @endforeach
                    </select>

                    <button class="rd-btn rd-btn--primary" type="submit">
                        <i class="ri-filter-3-line" aria-hidden="true"></i> Apply
                    </button>
                    @if ($level !== null)
                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.logs.index', ['file' => $current, 'lines' => $lines]) }}">Clear level filter</a>
                    @endif
                </div>
                <p class="rd-muted rd-nowrap">
                    @if ($current !== null)
                        {{ number_format(count($entries)) }} {{ Str::plural('entry', count($entries)) }}
                        @if ($level !== null)
                            at {{ strtoupper($level) }}
                        @endif
                    @endif
                </p>
            </form>
        </section>

        @if ($current === null)
            <div class="rd-card">
                <div class="rd-empty">
                    <i class="ri-file-list-3-line rd-empty__icon" aria-hidden="true"></i>
                    <p class="rd-empty__title">No log file yet</p>
                    <p class="rd-empty__body">
                        Nothing has been written to <code>{{ $directory }}</code>. The first
                        warning or error will create the file, and it appears here on refresh.
                    </p>
                </div>
            </div>
        @elseif ($entries === [])
            <div class="rd-card">
                <div class="rd-empty">
                    <i class="ri-file-search-line rd-empty__icon" aria-hidden="true"></i>
                    <p class="rd-empty__title">Nothing to show</p>
                    <p class="rd-empty__body">
                        The last {{ $lines }} lines of {{ $current }} contain no {{ $level !== null ? strtoupper($level).' entries' : 'entries' }}.
                        Read further back, or clear the level filter.
                    </p>
                    <div class="rd-empty__actions">
                        <a class="rd-btn rd-btn--ghost" href="{{ route('admin.logs.index', ['file' => $current, 'lines' => $lineChoices[count($lineChoices) - 1]]) }}">Read the last {{ $lineChoices[count($lineChoices) - 1] }} lines</a>
                    </div>
                </div>
            </div>
        @else
            <section class="rd-card rd-card--flush" aria-labelledby="log-entries-title">
                <div class="rd-card__header">
                    <div>
                        <p class="rd-card__eyebrow">Newest first</p>
                        <h2 class="rd-card__title" id="log-entries-title">{{ $current }}</h2>
                    </div>
                    <p class="rd-muted rd-nowrap">Last {{ $lines }} lines read</p>
                </div>
                <div class="rd-log" role="region" aria-labelledby="log-entries-title" tabindex="0">
                    @foreach ($entries as $entry)
                        <article class="rd-log__entry rd-log__entry--{{ $entry['level'] }}">
                            <header class="rd-log__meta">
                                <span class="rd-log__level">{{ strtoupper($entry['level']) }}</span>
                                <span class="rd-log__time">{{ $entry['time'] ?? 'no timestamp' }}</span>
                                @if ($entry['channel'] !== '')
                                    <span class="rd-log__channel">{{ $entry['channel'] }}</span>
                                @endif
                            </header>
                            <pre class="rd-log__text">{{ $entry['text'] }}</pre>
                            @if ($entry['trace'] !== [])
                                <details class="rd-log__trace">
                                    <summary>{{ count($entry['trace']) }} more {{ Str::plural('line', count($entry['trace'])) }}</summary>
                                    <pre class="rd-log__text">{{ implode("\n", $entry['trace']) }}</pre>
                                </details>
                            @endif
                        </article>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
@endsection
