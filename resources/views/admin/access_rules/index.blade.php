@extends('layouts.admin')
@section('title', 'Connection rules')

@php
    use App\Models\AccessRule;
    use App\Models\ControlRole;
@endphp

@section('content')
    @include('admin.partials.flash')

    <header class="rd-page-header">
        <div class="rd-page-header__copy">
            @include('admin.partials.breadcrumb', ['route' => 'admin.access-rules.index'])
            <p class="rd-page-header__eyebrow">People</p>
            <h1 class="rd-page-header__title">Connection rules</h1>
            <p class="rd-page-header__description">Who may reach which device. The first matching rule by priority decides; a session the rules deny is closed on the device's next heartbeat.</p>
        </div>
        <div class="rd-page-header__actions rd-actions--wrap">
            <a href="{{ route('admin.control-roles.index') }}" class="rd-btn rd-btn--ghost"><i class="ri-shield-star-line" aria-hidden="true"></i> Control roles</a>
            @if ($canEdit)
                <a href="{{ route('admin.access-rules.create') }}" class="rd-btn rd-btn--primary"><i class="ri-add-line" aria-hidden="true"></i> New rule</a>
            @endif
        </div>
    </header>

    <div class="rd-callout rd-callout--info">
        <i class="ri-information-line" aria-hidden="true"></i>
        <div>
            <strong>Enforcement is after the fact.</strong>
            The RustDesk client is already connected when the controlled device reports the session to
            <span class="rd-mono">/api/audit/conn</span>, so a denied session is queued for the existing force-disconnect
            channel and closes within one heartbeat (the client's poll interval). Refusing a connection before it starts
            would need the rendezvous server (<span class="rd-mono">hbbs</span>) to consult these rules; this server is not in
            that path. The connecting account is resolved from the controller's peer ID, so a session from an
            unknown peer is recorded but not closed.
        </div>
    </div>

    <div class="rd-card">
        <div class="rd-card__header">
            <div>
                <h2 class="rd-card__title">Default action</h2>
                <p class="rd-help">Applies when no rule matches. Allow keeps existing deployments working unchanged.</p>
            </div>
        </div>
        <div class="rd-card__body">
            <form method="POST" action="{{ route('admin.access-rules.default-action') }}" class="rd-actions rd-actions--wrap">
                @csrf
                @method('PUT')
                <label class="rd-check">
                    <input type="radio" name="default_action" value="{{ AccessRule::ACTION_ALLOW }}" @checked($defaultAction === AccessRule::ACTION_ALLOW) @disabled(! $canEdit)>
                    <span>Allow (default)</span>
                </label>
                <label class="rd-check">
                    <input type="radio" name="default_action" value="{{ AccessRule::ACTION_DENY }}" @checked($defaultAction === AccessRule::ACTION_DENY) @disabled(! $canEdit)>
                    <span>Deny</span>
                </label>
                @if ($canEdit)
                    <button type="submit" class="rd-btn rd-btn--ghost"><i class="ri-save-line" aria-hidden="true"></i> Save default</button>
                @endif
            </form>
        </div>
    </div>

    <div class="rd-card rd-card--flush">
        <div class="rd-table-wrap" role="region" aria-label="Connection rules" tabindex="0">
            <table class="rd-table">
                <thead>
                    <tr>
                        <th>Priority</th>
                        <th>Rule</th>
                        <th>Who</th>
                        <th>May reach</th>
                        <th>Outcome</th>
                        <th>Control role</th>
                        <th>State</th>
                        <th class="rd-table__actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($rules as $rule)
                    <tr>
                        <td class="rd-mono">{{ $rule->priority }}</td>
                        <td>
                            <span class="rd-table__primary">{{ $rule->name }}</span>
                            @if ($rule->note)
                                <span class="rd-help">{{ $rule->note }}</span>
                            @endif
                        </td>
                        <td>{{ $rule->subjectLabel() }}</td>
                        <td>{{ $rule->targetLabel() }}</td>
                        <td>
                            @if ($rule->isAllow())
                                <span class="rd-badge rd-badge--success">Allow</span>
                            @else
                                <span class="rd-badge rd-badge--danger">Deny</span>
                            @endif
                        </td>
                        <td>
                            @if ($rule->controlRole)
                                <span class="rd-badge rd-badge--muted">{{ $rule->controlRole->name }}</span>
                                @unless (ControlRole::ENFORCED)
                                    <span class="rd-help">not enforced yet</span>
                                @endunless
                            @else
                                <span class="rd-muted">—</span>
                            @endif
                        </td>
                        <td>
                            @if ($rule->enabled)
                                <span class="rd-badge rd-badge--online"><span class="dot"></span> Enabled</span>
                            @else
                                <span class="rd-badge rd-badge--offline"><span class="dot"></span> Disabled</span>
                            @endif
                        </td>
                        <td class="rd-table__actions">
                            <div class="rd-actions rd-actions--end rd-actions--wrap">
                                <a href="{{ route('admin.access-rules.edit', $rule) }}" class="rd-btn rd-btn--ghost">
                                    <i class="{{ $canEdit ? 'ri-pencil-line' : 'ri-eye-line' }}" aria-hidden="true"></i> {{ $canEdit ? 'Edit' : 'View' }}
                                </a>
                                @if ($canEdit)
                                    <form method="POST" action="{{ route('admin.access-rules.destroy', $rule) }}" class="m-0">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="rd-btn rd-btn--danger"
                                                data-confirm="Delete the rule '{{ $rule->name }}'? Every session it decides will fall back to the default action."
                                                aria-label="Delete rule {{ $rule->name }}" title="Delete rule">
                                            <i class="ri-delete-bin-line" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8">
                            <div class="rd-empty">
                                <i class="rd-empty__icon ri-shield-keyhole-line" aria-hidden="true"></i>
                                <p class="rd-empty__title">No rules yet</p>
                                <p class="rd-empty__body">Every connection is decided by the default action ({{ $defaultAction }}).</p>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @include('admin.partials.pagination', ['paginator' => $rules])
    </div>

    <div class="rd-card" data-access-tester>
        <div class="rd-card__header">
            <div>
                <h2 class="rd-card__title">Can this user reach this device?</h2>
                <p class="rd-help">Runs the same evaluator enforcement uses, so the answer is the decision the server would act on.</p>
            </div>
        </div>
        <div class="rd-card__body">
            <form class="rd-form-grid rd-form-grid--2" data-url="{{ route('admin.access-rules.test') }}">
                <div class="rd-field">
                    <label class="rd-label" for="test_user">User</label>
                    <div class="rd-combo" data-url="{{ route('admin.users.search') }}">
                        <input type="hidden" name="user_id" id="test_user_id">
                        <input type="text" class="rd-input rd-combo__input" id="test_user" placeholder="Search a user…" autocomplete="off">
                        <div class="rd-combo__menu"></div>
                    </div>
                </div>
                <div class="rd-field">
                    <label class="rd-label" for="test_device">Device</label>
                    <div class="rd-combo" data-url="{{ route('admin.devices.search') }}">
                        <input type="hidden" name="device_id" id="test_device_id">
                        <input type="text" class="rd-input rd-combo__input" id="test_device" placeholder="Search a device…" autocomplete="off">
                        <div class="rd-combo__menu"></div>
                    </div>
                </div>
                <div class="rd-actions">
                    <button type="submit" class="rd-btn rd-btn--primary"><i class="ri-search-eye-line" aria-hidden="true"></i> Check access</button>
                </div>
            </form>
            <div class="rd-stack rd-stack--sm" data-access-tester-result role="status" aria-live="polite"></div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
    $(function () {
        var $tester = $('[data-access-tester]');
        var $form = $tester.find('form');
        var $result = $tester.find('[data-access-tester-result]');

        $form.on('submit', function (event) {
            event.preventDefault();

            var userId = $form.find('#test_user_id').val();
            var deviceId = $form.find('#test_device_id').val();
            $result.empty();

            if (!userId || !deviceId) {
                $result.html($('<div class="rd-callout rd-callout--warning" role="alert">').text('Choose a user and a device first.'));
                return;
            }

            RD.api({
                url: $form.data('url'),
                method: 'POST',
                json: true,
                data: { user_id: userId, device_id: deviceId }
            }).done(function (data) {
                var tone = data.allowed ? 'success' : 'danger';
                var verdict = data.allowed ? 'Allowed' : 'Denied';
                var $callout = $('<div class="rd-callout">').addClass('rd-callout--' + tone);

                $callout.append($('<i class="ri-shield-check-line" aria-hidden="true">'));
                var $copy = $('<div>');
                $copy.append($('<strong>').text(verdict + ': ' + data.subject + ' → ' + data.target));
                $copy.append($('<p>').text(data.reason));
                $callout.append($copy);

                $result.append($callout);

                if (data.rule) {
                    $result.append($('<p class="rd-help">').text(
                        'Matching rule: ' + data.rule.name + ' (' + data.rule.action + ', priority ' + data.rule.priority + ')'
                        + (data.rule.control_role ? ' with control role ' + data.rule.control_role : '')
                        + (data.rule.control_role && !data.control_role_enforced ? ' — not enforced yet' : '')
                    ));
                }
            }).fail(function (xhr) {
                var message = xhr.status === 403
                    ? 'This user or device is outside your administrative scope.'
                    : 'The check could not be completed.';
                $result.html($('<div class="rd-callout rd-callout--danger" role="alert">').text(message));
            });
        });
    });
</script>
@endpush
