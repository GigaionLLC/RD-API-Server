{{--
    A RustDesk ID as a person reads it — grouped in threes — with a copy button that puts the
    unbroken value on the clipboard, because the ID is read off one device and pasted into
    another. $peerId is the raw value; $label says which ID is copied for screen readers.
--}}
@php
    $plainPeerId = \App\Support\PeerId::plain($peerId ?? '');
    $groupedPeerId = \App\Support\PeerId::grouped($peerId ?? '');
    $peerIdLabel = $label ?? 'RustDesk ID';
@endphp
@if ($plainPeerId !== '')
    <span class="rd-peer-id">
        <span class="rd-peer-id__value">{{ $groupedPeerId }}</span>
        <button type="button" class="rd-peer-id__copy" data-copy-text="{{ $plainPeerId }}"
                aria-label="Copy {{ $peerIdLabel }} {{ $groupedPeerId }}" title="Copy {{ $peerIdLabel }}">
            <i class="ri-file-copy-line" aria-hidden="true"></i>
        </button>
    </span>
@else
    <span class="rd-muted">—</span>
@endif
