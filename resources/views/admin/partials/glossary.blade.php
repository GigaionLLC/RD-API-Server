{{--
    What the words on this page mean, one sentence each.
    The sentences live in App\Support\RustDeskTerms so every page that shows a term agrees.
--}}
@php($terms = \App\Support\RustDeskTerms::all())

<section class="rd-card rd-card--quiet" aria-labelledby="glossary-title">
    <div class="rd-card__header">
        <h2 class="rd-card__title" id="glossary-title">What these words mean</h2>
    </div>
    <div class="rd-card__body">
        <dl class="rd-setting-list">
            @foreach ($terms as $term => $explanation)
                <div class="rd-setting-row">
                    <dt class="rd-setting-row__copy">
                        <span class="rd-setting-row__label">{{ $term }}</span>
                    </dt>
                    <dd class="rd-setting-row__value">
                        <span class="rd-help">{{ $explanation }}</span>
                    </dd>
                </div>
            @endforeach
        </dl>
    </div>
</section>
