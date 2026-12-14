<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessRule;
use App\Models\ControlRole;
use App\Services\AdminScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Control roles: named in-session permission sets attached to an allow rule
 * (docs/modernization/12-access-control-design.md §Layer 2).
 *
 * They are recorded and shown, and labeled "not enforced yet" in the UI: the RustDesk clients this
 * server supports (1.4.9–1.5.5) accept those permission keys only as device-wide pushed options,
 * which cannot be limited to the rule's subject. See docs/access-rules.md.
 *
 * Authorization mirrors the access-rule pages: `access_rules.*`, with writes restricted to an
 * unrestricted administrator because a control role changes what a granted session may do.
 */
class ControlRoleController extends Controller
{
    public function __construct(private readonly AdminScopeService $scope) {}

    public function index(Request $request): View
    {
        $roles = ControlRole::query()
            ->withCount('accessRules')
            ->orderBy('name')
            ->paginate(20);

        return view('admin.control_roles.index', [
            'roles' => $roles,
            'canEdit' => $this->canEdit($request),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorizeWrite($request);

        return view('admin.control_roles.create', [
            'role' => new ControlRole(['perms' => []]),
            'canEdit' => true,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);

        ControlRole::create($this->validated($request));

        return redirect()
            ->route('admin.control-roles.index')
            ->with('status', 'Control role created.');
    }

    public function edit(Request $request, ControlRole $controlRole): View
    {
        return view('admin.control_roles.edit', [
            'role' => $controlRole,
            'canEdit' => $this->canEdit($request),
            'usedBy' => AccessRule::query()->where('control_role_id', $controlRole->id)->count(),
        ]);
    }

    public function update(Request $request, ControlRole $controlRole): RedirectResponse
    {
        $this->authorizeWrite($request);

        $controlRole->fill($this->validated($request))->save();

        return redirect()
            ->route('admin.control-roles.index')
            ->with('status', 'Control role updated.');
    }

    public function destroy(Request $request, ControlRole $controlRole): RedirectResponse
    {
        $this->authorizeWrite($request);

        // access_rules.control_role_id is nullOnDelete, so the rules stay and simply lose the set.
        $controlRole->delete();

        return redirect()
            ->route('admin.control-roles.index')
            ->with('status', 'Control role deleted. Rules that used it keep their access decision.');
    }

    private function canEdit(Request $request): bool
    {
        $actor = $request->user();

        return $actor !== null
            && $actor->hasPermission('access_rules.edit')
            && $this->scope->isUnrestricted($actor, 'access_rules.edit');
    }

    private function authorizeWrite(Request $request): void
    {
        $this->scope->authorizeUnrestricted($request->user(), 'access_rules.edit');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('control_roles', 'name')->ignore($this->routeRoleId($request)),
            ],
            'note' => ['nullable', 'string', 'max:255'],
            'perms' => ['nullable', 'array'],
            'perms.*' => ['string', Rule::in(array_keys(ControlRole::CAPABILITIES))],
        ]);

        // Every capability is stored explicitly: an unchecked box is a denial, and a stored row
        // must not leave a capability to a default.
        $perms = [];
        foreach (array_keys(ControlRole::CAPABILITIES) as $capability) {
            $perms[$capability] = in_array($capability, (array) ($data['perms'] ?? []), true);
        }

        return [
            'name' => $data['name'],
            'note' => $data['note'] ?? null,
            'perms' => $perms,
        ];
    }

    /**
     * The bound model on an update request, so the unique-name rule ignores the row being edited.
     */
    private function routeRoleId(Request $request): ?int
    {
        $route = $request->route();
        $role = $route === null ? null : $route->parameter('controlRole');

        return $role instanceof ControlRole ? (int) $role->id : null;
    }
}
