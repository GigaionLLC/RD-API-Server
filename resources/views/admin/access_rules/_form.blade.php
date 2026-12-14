@php
    use App\Models\AccessRule;
    use App\Models\ControlRole;

    $subjectScope = $rule->subject_group_id ? 'group' : 'user';
    $targetScope = $rule->target_device_id ? 'device' : ($rule->target_device_group_id ? 'device_group' : 'all');
@endphp

@if ($errors->any())
    <div class="rd-callout rd-callout--danger" role="alert">
        <i class="ri-error-warning-line" aria-hidden="true"></i>
        <div><strong>The rule was not saved.</strong> {{ $errors->first() }}</div>
    </div>
@endif

<div class="rd-form-grid rd-form-grid--2">
    <div class="rd-field">
        <label class="rd-label" for="name">Name</label>
        <input class="rd-input" id="name" name="name" value="{{ old('name', $rule->name) }}" required
               @disabled(! $canEdit)
               @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
        @error('name')<span class="rd-help rd-help--error" id="name-error">{{ $message }}</span>@enderror
    </div>

    <div class="rd-field">
        <label class="rd-label" for="priority">Priority</label>
        <input class="rd-input" id="priority" name="priority" type="number" min="1" max="65535"
               value="{{ old('priority', $rule->priority ?? 100) }}" required
               @disabled(! $canEdit)
               aria-describedby="priority-help">
        <span class="rd-help" id="priority-help">Lowest number is evaluated first; equal priorities fall back to the oldest rule.</span>
    </div>
</div>

<div class="rd-form-grid rd-form-grid--2">
    <div class="rd-field">
        <label class="rd-label" for="action">Outcome</label>
        <select class="rd-select" id="action" name="action" data-rule-action @disabled(! $canEdit)>
            <option value="{{ AccessRule::ACTION_ALLOW }}" @selected(old('action', $rule->action) === AccessRule::ACTION_ALLOW)>Allow the connection</option>
            <option value="{{ AccessRule::ACTION_DENY }}" @selected(old('action', $rule->action) === AccessRule::ACTION_DENY)>Deny the connection</option>
        </select>
    </div>

    <div class="rd-field">
        <span class="rd-label">State</span>
        <label class="rd-check">
            <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $rule->enabled ?? true)) @disabled(! $canEdit)>
            <span>Enabled (disabled rules are skipped by the evaluator)</span>
        </label>
    </div>
</div>

<fieldset class="rd-fieldset-reset rd-stack rd-stack--lg" @disabled(! $canEdit)>
    <div class="rd-field">
        <span class="rd-label" id="subject-scope-label">Who</span>
        <div class="rd-actions rd-actions--wrap" role="radiogroup" aria-labelledby="subject-scope-label">
            <label class="rd-check">
                <input type="radio" name="subject_scope" value="user" @checked($subjectScope === 'user') data-scope-toggle="subject" data-scope-key="user">
                <span>A user</span>
            </label>
            <label class="rd-check">
                <input type="radio" name="subject_scope" value="group" @checked($subjectScope === 'group') data-scope-toggle="subject" data-scope-key="group">
                <span>A user group</span>
            </label>
        </div>
    </div>

    <div class="rd-field" data-scope-panel="subject:user">
        <label class="rd-label" for="subject_user">User</label>
        {{-- Searched, not listed: a deployment has more users than a <select> can hold. --}}
        <div class="rd-combo" data-url="{{ route('admin.users.search') }}">
            <input type="hidden" name="subject_user_id" id="subject_user_id" value="{{ $rule->subject_user_id }}">
            <input type="text" class="rd-input rd-combo__input" id="subject_user"
                   value="{{ $rule->subject_user_id ? $subjectLabel : '' }}"
                   placeholder="Search a user…" autocomplete="off" aria-describedby="subject-user-help">
            <div class="rd-combo__menu"></div>
        </div>
        <span class="rd-help" id="subject-user-help">This account is the subject of the rule.</span>
    </div>

    <div class="rd-field" data-scope-panel="subject:group">
        <label class="rd-label" for="subject_group">User group</label>
        <div class="rd-combo" data-url="{{ route('admin.groups.search') }}">
            <input type="hidden" name="subject_group_id" id="subject_group_id" value="{{ $rule->subject_group_id }}">
            <input type="text" class="rd-input rd-combo__input" id="subject_group"
                   value="{{ $rule->subject_group_id ? $subjectLabel : '' }}"
                   placeholder="Search a user group…" autocomplete="off" aria-describedby="subject-group-help">
            <div class="rd-combo__menu"></div>
        </div>
        <span class="rd-help" id="subject-group-help">Every member of this group is the subject of the rule.</span>
    </div>

    <div class="rd-field">
        <span class="rd-label" id="target-scope-label">What they may reach</span>
        <div class="rd-actions rd-actions--wrap" role="radiogroup" aria-labelledby="target-scope-label">
            <label class="rd-check">
                <input type="radio" name="target_scope" value="all" @checked($targetScope === 'all') data-scope-toggle="target" data-scope-key="all">
                <span>All devices</span>
            </label>
            <label class="rd-check">
                <input type="radio" name="target_scope" value="device" @checked($targetScope === 'device') data-scope-toggle="target" data-scope-key="device">
                <span>One device</span>
            </label>
            <label class="rd-check">
                <input type="radio" name="target_scope" value="device_group" @checked($targetScope === 'device_group') data-scope-toggle="target" data-scope-key="device_group">
                <span>A device group</span>
            </label>
        </div>
    </div>

    <div class="rd-field" data-scope-panel="target:device">
        <label class="rd-label" for="target_device">Device</label>
        <div class="rd-combo" data-url="{{ route('admin.devices.search') }}">
            <input type="hidden" name="target_device_id" id="target_device_id" value="{{ $rule->target_device_id }}">
            <input type="text" class="rd-input rd-combo__input" id="target_device"
                   value="{{ $rule->target_device_id ? $targetLabel : '' }}"
                   placeholder="Search a device…" autocomplete="off" aria-describedby="target-device-help">
            <div class="rd-combo__menu"></div>
        </div>
        <span class="rd-help" id="target-device-help">The rule applies to this device only.</span>
    </div>

    <div class="rd-field" data-scope-panel="target:device_group">
        <label class="rd-label" for="target_device_group">Device group</label>
        <div class="rd-combo" data-url="{{ route('admin.device-groups.search') }}">
            <input type="hidden" name="target_device_group_id" id="target_device_group_id" value="{{ $rule->target_device_group_id }}">
            <input type="text" class="rd-input rd-combo__input" id="target_device_group"
                   value="{{ $rule->target_device_group_id ? $targetLabel : '' }}"
                   placeholder="Search a device group…" autocomplete="off" aria-describedby="target-group-help">
            <div class="rd-combo__menu"></div>
        </div>
        <span class="rd-help" id="target-group-help">The rule applies to every device in this group.</span>
    </div>

    <div class="rd-field" data-rule-control-role>
        <label class="rd-label" for="control_role_id">Control role (in-session permissions)</label>
        <select class="rd-select" id="control_role_id" name="control_role_id" aria-describedby="control-role-help">
            <option value="">No control role</option>
            @foreach ($controlRoles as $controlRole)
                <option value="{{ $controlRole->id }}" @selected((int) old('control_role_id', $rule->control_role_id) === (int) $controlRole->id)>{{ $controlRole->name }}</option>
            @endforeach
        </select>
        <span class="rd-help" id="control-role-help">
            Only used by allow rules. {{ ControlRole::enforcementNotice() }}
            <a href="{{ route('admin.control-roles.index') }}">Manage control roles</a>.
        </span>
    </div>

    <div class="rd-field">
        <label class="rd-label" for="note">Note</label>
        <input class="rd-input" id="note" name="note" value="{{ old('note', $rule->note) }}" maxlength="255">
    </div>
</fieldset>

@push('scripts')
<script>
    $(function () {
        // The radios only select which picker is authoritative; the server stores the ids, so the
        // inactive picker's id is cleared instead of trusted.
        function refreshScopes() {
            ['subject', 'target'].forEach(function (kind) {
                var $chosen = $('input[data-scope-toggle="' + kind + '"]:checked');
                var key = $chosen.length ? $chosen.val() : null;

                $('[data-scope-panel^="' + kind + ':"]').each(function () {
                    var $panel = $(this);
                    var visible = $panel.attr('data-scope-panel') === kind + ':' + key;
                    $panel.prop('hidden', !visible);

                    if (!visible) {
                        $panel.find('input[type="hidden"]').val('');
                        $panel.find('.rd-combo__chip').remove();
                        $panel.find('.rd-combo__input').val('');
                    }
                });
            });

            // A deny rule grants nothing, so its control-role field is meaningless.
            var deny = $('#action').val() === @json(\App\Models\AccessRule::ACTION_DENY);
            $('[data-rule-control-role]').prop('hidden', deny);
            if (deny) {
                $('#control_role_id').val('');
            }
        }

        $('input[data-scope-toggle]').on('change', refreshScopes);
        $('#action').on('change', refreshScopes);
        refreshScopes();
    });
</script>
@endpush
