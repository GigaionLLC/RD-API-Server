<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessRule;
use App\Models\ControlRole;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\User;
use App\Services\AccessRuleService;
use App\Services\AdminScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Connection rules — the ordered allow/deny list enforced on reported sessions, plus the
 * "can user X reach device Y?" tester that runs the exact evaluator enforcement uses.
 *
 * Authorization: `access_rules.view` may read the list and run the tester (a scoped delegate may
 * only test pairs inside their own boundary). Writing a rule can grant any user reach to any
 * device, which is a privilege-escalation surface, so `access_rules.edit` additionally requires an
 * unrestricted administrator — the same rule this console already applies to admin roles and SSO
 * role mappings.
 */
class AccessRuleController extends Controller
{
    public function __construct(
        private readonly AdminScopeService $scope,
        private readonly AccessRuleService $rules,
    ) {}

    public function index(Request $request): View
    {
        $actor = $request->user();
        $rules = AccessRule::query()
            ->with(['subjectUser', 'subjectGroup', 'targetDevice', 'targetDeviceGroup', 'controlRole'])
            ->inEvaluationOrder()
            ->paginate(20);

        return view('admin.access_rules.index', [
            'rules' => $rules,
            'canEdit' => $this->canEdit($actor),
            'defaultAction' => $this->rules->defaultAction(),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorizeWrite($request);

        return view('admin.access_rules.create', [
            'rule' => new AccessRule([
                'action' => AccessRule::ACTION_ALLOW,
                'priority' => 100,
                'enabled' => true,
            ]),
            'controlRoles' => $this->controlRoles(),
            'subjectLabel' => '',
            'targetLabel' => '',
            'canEdit' => true,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);

        AccessRule::create($this->validated($request));

        return redirect()
            ->route('admin.access-rules.index')
            ->with('status', 'Access rule created.');
    }

    public function edit(Request $request, AccessRule $accessRule): View
    {
        return view('admin.access_rules.edit', [
            'rule' => $accessRule->load(['subjectUser', 'subjectGroup', 'targetDevice', 'targetDeviceGroup']),
            'controlRoles' => $this->controlRoles(),
            // Only the currently selected rows are loaded; the pickers search the rest.
            'subjectLabel' => $this->subjectName($accessRule->subjectUser, $accessRule->subjectGroup),
            'targetLabel' => $this->targetName($accessRule->targetDevice, $accessRule->targetDeviceGroup),
            'canEdit' => $this->canEdit($request->user()),
        ]);
    }

    public function update(Request $request, AccessRule $accessRule): RedirectResponse
    {
        $this->authorizeWrite($request);

        $accessRule->fill($this->validated($request))->save();

        return redirect()
            ->route('admin.access-rules.index')
            ->with('status', 'Access rule updated.');
    }

    public function destroy(Request $request, AccessRule $accessRule): RedirectResponse
    {
        $this->authorizeWrite($request);

        $accessRule->delete();

        return redirect()
            ->route('admin.access-rules.index')
            ->with('status', 'Access rule deleted.');
    }

    /**
     * Save the action that applies when no rule matches. Allow stays the default so installing
     * this release never closes an existing deployment's connections.
     */
    public function updateDefaultAction(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);

        $data = $request->validate([
            'default_action' => ['required', 'string', Rule::in(AccessRule::ACTIONS)],
        ]);

        $this->rules->setDefaultAction($data['default_action']);

        return redirect()
            ->route('admin.access-rules.index')
            ->with('status', 'Default action saved.');
    }

    /**
     * POST /admin/access-rules/test — the tester. Runs AccessRuleService::evaluate(), the same call
     * enforcement makes, and returns its fields so the console cannot show a different answer.
     */
    public function test(Request $request): JsonResponse
    {
        $actor = $request->user();

        // No `exists:` rule here on purpose: for a scoped delegate, an out-of-scope id must answer
        // the same 403 whether or not it exists, so the tester cannot be used to probe ids.
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'device_id' => ['required', 'integer', 'min:1'],
        ]);

        $this->scope->authorizeUserId($actor, (int) $data['user_id'], 'access_rules.view');
        $this->scope->authorizeDeviceIds($actor, [(int) $data['device_id']], 'access_rules.view');

        $user = User::query()->findOrFail((int) $data['user_id']);
        $device = Device::query()->findOrFail((int) $data['device_id']);

        return response()->json($this->rules->evaluate($user, $device)->toArray());
    }

    private function canEdit(User $actor): bool
    {
        return $actor->hasPermission('access_rules.edit')
            && $this->scope->isUnrestricted($actor, 'access_rules.edit');
    }

    /**
     * Text the subject picker starts with. The nullable parameter keeps the fallback explicit:
     * the relation may not be loaded, and a blank box is a valid answer there.
     */
    private function subjectName(?User $user, ?Group $group): string
    {
        return $user->username ?? $group->name ?? '';
    }

    private function targetName(?Device $device, ?DeviceGroup $group): string
    {
        return $device?->alias ?: $device?->rustdesk_id ?: $group?->name ?: '';
    }

    private function authorizeWrite(Request $request): void
    {
        $this->scope->authorizeUnrestricted($request->user(), 'access_rules.edit');
    }

    /**
     * @return Collection<int, ControlRole>
     */
    private function controlRoles(): Collection
    {
        return ControlRole::query()->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Server-side validation for a rule: exactly one subject, at most one target (none = every
     * device), the referenced rows must exist, and a deny rule carries no control role.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'action' => ['required', 'string', Rule::in(AccessRule::ACTIONS)],
            'priority' => ['required', 'integer', 'min:1', 'max:65535'],
            'subject_user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'subject_group_id' => ['nullable', 'integer', 'min:1', 'exists:groups,id'],
            'target_device_id' => ['nullable', 'integer', 'min:1', 'exists:devices,id'],
            'target_device_group_id' => ['nullable', 'integer', 'min:1', 'exists:device_groups,id'],
            'control_role_id' => ['nullable', 'integer', 'min:1', 'exists:control_roles,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $subjectUser = $data['subject_user_id'] ?? null;
        $subjectGroup = $data['subject_group_id'] ?? null;
        if (($subjectUser === null) === ($subjectGroup === null)) {
            throw ValidationException::withMessages([
                'subject' => 'Choose exactly one subject: a user or a user group.',
            ]);
        }

        $targetDevice = $data['target_device_id'] ?? null;
        $targetGroup = $data['target_device_group_id'] ?? null;
        if ($targetDevice !== null && $targetGroup !== null) {
            throw ValidationException::withMessages([
                'target' => 'Choose one target: a device, a device group, or all devices.',
            ]);
        }

        return [
            'name' => $data['name'],
            'action' => $data['action'],
            'priority' => (int) $data['priority'],
            'enabled' => $request->boolean('enabled'),
            'subject_user_id' => $subjectUser,
            'subject_group_id' => $subjectGroup,
            'target_device_id' => $targetDevice,
            'target_device_group_id' => $targetGroup,
            // A deny rule grants nothing, so a control role on it would be a contradiction.
            'control_role_id' => $data['action'] === AccessRule::ACTION_ALLOW
                ? ($data['control_role_id'] ?? null)
                : null,
            'note' => $data['note'] ?? null,
        ];
    }
}
