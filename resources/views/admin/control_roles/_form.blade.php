@php
    use App\Models\ControlRole;

    $selected = old('perms', $role->grantedCapabilities());
    $selected = is_array($selected) ? $selected : [];
@endphp

@if ($errors->any())
    <div class="rd-callout rd-callout--danger" role="alert">
        <i class="ri-error-warning-line" aria-hidden="true"></i>
        <div><strong>The control role was not saved.</strong> {{ $errors->first() }}</div>
    </div>
@endif

<div class="rd-field">
    <label class="rd-label" for="name">Name</label>
    <input class="rd-input" id="name" name="name" value="{{ old('name', $role->name) }}" required maxlength="255"
           @disabled(! $canEdit)
           @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
    @error('name')<span class="rd-help rd-help--error" id="name-error">{{ $message }}</span>@enderror
</div>

<div class="rd-field">
    <span class="rd-label" id="perms-label">Capabilities this role grants</span>
    <span class="rd-help">Anything not selected is denied. Recorded for now; the client does not accept a per-session set yet.</span>
    <div class="rd-form-grid rd-form-grid--2" role="group" aria-labelledby="perms-label">
        @foreach (ControlRole::CAPABILITIES as $capability => $label)
            <label class="rd-check">
                <input type="checkbox" name="perms[]" value="{{ $capability }}" @checked(in_array($capability, $selected, true)) @disabled(! $canEdit)>
                <span>{{ $label }}</span>
            </label>
        @endforeach
    </div>
    @error('perms')<span class="rd-help rd-help--error">{{ $message }}</span>@enderror
</div>

<div class="rd-field">
    <label class="rd-label" for="note">Note</label>
    <input class="rd-input" id="note" name="note" value="{{ old('note', $role->note) }}" maxlength="255">
</div>
