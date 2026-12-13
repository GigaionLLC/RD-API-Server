@extends('layouts.admin')
@section('title', 'Setup guide')

@section('content')
    <div class="rd-stack rd-stack--lg">
        <header class="rd-page-header">
            <div class="rd-page-header__copy">
                @include('admin.partials.breadcrumb', ['route' => 'admin.setup'])
                <p class="rd-page-header__eyebrow">Guided setup</p>
                <h1 class="rd-page-header__title">Setup guide</h1>
                <p class="rd-page-header__description">
                    Work through these steps in order. Each one says why it matters and opens the
                    page where it is done — nothing on this page changes a setting.
                </p>
            </div>
        </header>

        <div class="rd-callout rd-callout--{{ $progress['remaining'] === 0 ? 'success' : 'info' }}">
            <i class="ri-{{ $progress['remaining'] === 0 ? 'checkbox-circle' : 'route' }}-line" aria-hidden="true"></i>
            <p>
                <strong>{{ $progress['done'] }} of {{ $progress['total'] }} required steps done.</strong>
                @if ($progress['remaining'] === 0)
                    The server is configured for clients to connect and be managed.
                @else
                    {{ $progress['remaining'] }} {{ $progress['remaining'] === 1 ? 'step is' : 'steps are' }} still waiting;
                    the optional steps below are worth a look once those are done.
                @endif
            </p>
        </div>

        <section aria-labelledby="setup-steps-title">
            <h2 class="visually-hidden" id="setup-steps-title">Setup steps, in order</h2>

            <ol class="rd-stack rd-stack--lg">
                @foreach ($steps as $step)
                    @php
                        $status = match (true) {
                            $step['done'] === null => ['text' => 'Information', 'tone' => 'info'],
                            $step['done'] === true => ['text' => 'Done', 'tone' => 'success'],
                            $step['required'] => ['text' => 'Not done', 'tone' => 'warning'],
                            default => ['text' => 'Not done', 'tone' => 'muted'],
                        };
                        $titleId = 'setup-step-'.$step['key'];
                    @endphp
                    <li>
                        <article class="rd-card" aria-labelledby="{{ $titleId }}">
                            <div class="rd-card__header">
                                <div>
                                    <p class="rd-card__eyebrow">
                                        {{ $step['required'] ? 'Required step' : 'Optional step' }}
                                    </p>
                                    <h3 class="rd-card__title" id="{{ $titleId }}">
                                        <i class="{{ $step['icon'] }} rd-muted" aria-hidden="true"></i>
                                        {{ $step['title'] }}
                                    </h3>
                                </div>
                                <span class="rd-badge rd-badge--{{ $status['tone'] }}">{{ $status['text'] }}</span>
                            </div>
                            <div class="rd-card__body rd-stack rd-stack--sm">
                                <p class="rd-text">{{ $step['why'] }}</p>
                                <p class="rd-help"><strong>Current state:</strong> {{ $step['detail'] }}</p>
                                <div class="rd-actions">
                                    <a href="{{ route($step['route'], ['from' => 'setup']) }}" class="rd-btn rd-btn--primary">
                                        <i class="ri-arrow-right-line" aria-hidden="true"></i>
                                        Open {{ $step['link'] }}
                                    </a>
                                </div>
                            </div>
                        </article>
                    </li>
                @endforeach
            </ol>
        </section>

        <p class="rd-help">
            This page only reads the current configuration. Changing anything happens on the page
            each step links to, so the checklist cannot fall out of step with the server.
        </p>

        @include('admin.partials.glossary')
    </div>
@endsection
