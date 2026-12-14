<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AddressBook;
use App\Models\AdminRole;
use App\Models\AuthToken;
use App\Models\DeployToken;
use App\Models\Device;
use App\Models\Group;
use App\Models\LdapIdentity;
use App\Models\StrategyAssignment;
use App\Models\User;
use App\Models\UserThird;
use App\Models\VerifyCode;
use App\Services\AccountCredentialService;
use App\Services\AdminScopeService;
use App\Services\UserSecurity;
use App\Support\AccountPasswordPolicy;
use App\Support\ProtectedAdministrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * User account management: CRUD plus a password reset.
 */
class UserController extends Controller
{
    /**
     * How many owned devices / address books the edit page lists. The counts stay exact; the
     * list is a preview with a link to the full page, so an account owning thousands of devices
     * costs the same to render as one owning three.
     */
    private const OWNED_PREVIEW = 8;

    /**
     * Account states the list can be filtered by, in the order the select offers them.
     *
     * @var list<int>
     */
    private const FILTERABLE_STATUSES = [
        User::STATUS_NORMAL,
        User::STATUS_DISABLED,
        User::STATUS_UNVERIFIED,
    ];

    public function __construct(
        private readonly AdminScopeService $scope,
        private readonly AccountCredentialService $credentials,
        private readonly UserSecurity $security,
    ) {}

    /**
     * GET /admin/users/search?q= — live picker results (id + username) for the searchable
     * combobox, capped, so user pickers stay usable with many accounts.
     */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $users = $this->scope->scopeUsers(User::query(), $request->user(), 'users.view')
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('username', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")))
            ->orderBy('username')
            ->limit(20)
            ->get(['id', 'username']);

        return response()->json($users->map(fn (User $u) => [
            'id' => $u->id,
            'text' => (string) $u->username,
        ])->all());
    }

    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $status = $request->query('status');
        $statusFilter = is_numeric($status) && in_array((int) $status, self::FILTERABLE_STATUSES, true)
            ? (int) $status
            : null;

        $actor = $request->user();
        $users = $this->scope->scopeUsers(User::query(), $actor, 'users.view')
            ->withExists('adminRoles')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(fn ($search) => $search
                    ->where('username', 'like', "%{$q}%")
                    ->orWhere('email', 'like', "%{$q}%")
                    ->orWhere('display_name', 'like', "%{$q}%"));
            })
            ->when($statusFilter !== null, fn ($query) => $query->where('status', $statusFilter))
            ->orderBy('username')
            ->paginate(20)
            ->appends($request->query());

        // Counts beside the status filter: one grouped query over the same scope and search,
        // so the numbers cannot drift from the list they describe.
        $filterCounts = $this->statusCounts($actor, $q);

        $canEdit = $request->user()->hasPermission('users.edit');
        $canManageAdminAccess = (bool) $request->user()->is_admin;

        // Devices owned, per user on this page: the delete dialog has to say how many lose
        // their owner, and one grouped query is cheaper than a count per row.
        $deviceCounts = Device::query()
            ->whereIn('user_id', $users->getCollection()->pluck('id'))
            ->selectRaw('user_id, COUNT(*) as c')
            ->groupBy('user_id')
            ->pluck('c', 'user_id');

        return view('admin.users.index', compact('users', 'q', 'statusFilter', 'filterCounts', 'canEdit', 'canManageAdminAccess', 'deviceCounts'));
    }

    /**
     * Users per account status for the current search, keyed by status code plus `all`.
     *
     * @return array{all: int, byStatus: array<int, int>}
     */
    private function statusCounts(User $actor, string $q): array
    {
        $rows = $this->scope->scopeUsers(User::query(), $actor, 'users.view')
            ->when($q !== '', fn ($query) => $query->where(fn ($search) => $search
                ->where('username', 'like', "%{$q}%")
                ->orWhere('email', 'like', "%{$q}%")
                ->orWhere('display_name', 'like', "%{$q}%")))
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $byStatus = [];
        $all = 0;
        foreach ($rows as $code => $count) {
            $byStatus[(int) $code] = (int) $count;
            $all += (int) $count;
        }

        return ['all' => $all, 'byStatus' => $byStatus];
    }

    /**
     * Bulk action on the selected users: enable, disable, set group, or delete. Destructive
     * actions (disable / delete) skip the acting admin so they can't lock themselves out.
     */
    public function bulkUpdate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
            'action' => ['required', Rule::in(['enable', 'disable', 'delete', 'group'])],
            'value' => ['nullable', 'integer'],
        ]);

        $ids = array_map('intval', $data['ids']);
        $actor = $request->user();
        $this->scope->authorizeUserIds($actor, array_values($ids), 'users.edit');

        if (! $actor->is_admin && User::query()
            ->whereIn('id', $ids)
            ->where(fn ($query) => $query->where('is_admin', true)->orWhereHas('adminRoles'))
            ->exists()) {
            abort(403, 'Only a full administrator may bulk-update privileged accounts.');
        }

        $self = (int) $actor->id;
        // Mass builder writes below fire no model events, so the break-glass account is excluded
        // here rather than by an observer. Disabling or deleting it would remove the last way back
        // into a console whose identity provider is broken.
        $protectedIds = ProtectedAdministrator::idsWithin($ids);
        $protect = static fn (array $list): array => array_values(array_filter(
            $list,
            fn (int $id): bool => $id !== $self && ! in_array($id, $protectedIds, true),
        ));

        switch ($data['action']) {
            case 'enable':
                $count = User::whereIn('id', $ids)->update(['status' => User::STATUS_NORMAL]);
                $msg = "Enabled {$count} user(s).";
                break;
            case 'disable':
                $count = User::whereIn('id', $protect($ids))->update(['status' => User::STATUS_DISABLED]);
                $msg = "Disabled {$count} user(s).";
                break;
            case 'delete':
                $count = $this->deleteAccounts($protect($ids));
                $msg = "Deleted {$count} user(s). Their devices are now unassigned and their tokens revoked.";
                break;
            default: // group
                $value = $data['value'] ?? null;
                if ($value !== null && ! Group::whereKey($value)->exists()) {
                    return back()->withErrors(['value' => 'The selected group no longer exists.']);
                }
                if ($value === null) {
                    $this->scope->authorizeUnrestricted($actor, 'users.edit');
                } else {
                    $this->scope->authorizeUserGroup($actor, (int) $value, 'users.edit');
                }
                $count = User::whereIn('id', $ids)->update(['group_id' => $value]);
                $msg = "Updated the group on {$count} user(s).";
                break;
        }

        return back()->with('status', $msg);
    }

    public function create(Request $request): View
    {
        $user = new User(['status' => User::STATUS_NORMAL, 'login_verify' => User::LOGIN_VERIFY_OFF]);
        $canManageAdminAccess = (bool) $request->user()->is_admin;

        return view('admin.users.create', compact('user', 'canManageAdminAccess'));
    }

    public function store(Request $request): RedirectResponse
    {
        $canManageAdminAccess = (bool) $request->user()->is_admin;
        $data = $request->validate([
            'username' => ['required', 'string', 'max:255', 'unique:users,username'],
            'email' => [
                Rule::requiredIf($request->input('login_verify') === User::LOGIN_VERIFY_EMAIL),
                'nullable',
                'email',
                'max:255',
            ],
            'display_name' => ['nullable', 'string', 'max:255'],
            'password' => AccountPasswordPolicy::rules(),
            'is_admin' => [Rule::prohibitedIf(! $canManageAdminAccess), 'nullable', 'boolean'],
            'status' => ['required', 'integer', Rule::in([User::STATUS_NORMAL, User::STATUS_DISABLED, User::STATUS_UNVERIFIED])],
            'force_sso' => ['nullable', 'boolean'],
            'login_verify' => ['required', Rule::in([User::LOGIN_VERIFY_OFF, User::LOGIN_VERIFY_EMAIL])],
            'two_factor_enabled' => ['missing'],
            'two_factor_secret' => ['missing'],
            'two_factor_confirmed_at' => ['missing'],
            'two_factor_recovery_codes' => ['missing'],
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $data['is_admin'] = $canManageAdminAccess && (bool) ($data['is_admin'] ?? false);
        $data['force_sso'] = (bool) ($data['force_sso'] ?? false);
        $data['two_factor_enabled'] = false;
        $data['two_factor_secret'] = null;
        $data['two_factor_confirmed_at'] = null;
        $data['two_factor_recovery_codes'] = null;

        if (! $this->scope->isUnrestricted($request->user(), 'users.edit')) {
            if (($data['group_id'] ?? null) === null) {
                abort(403, 'Scoped user managers must create users inside their assigned groups.');
            }
            $this->scope->authorizeUserGroup($request->user(), (int) $data['group_id'], 'users.edit');
        }

        User::create($data);

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'User created.');
    }

    public function edit(Request $request, User $user): View
    {
        $this->scope->authorizeUser($request->user(), $user, 'users.view');
        $this->authorizePrivilegedAccountManagement($request, $user);

        $canEdit = $request->user()->hasPermission('users.edit');
        $canManageAdminAccess = (bool) $request->user()->is_admin;
        $adminRoles = $canManageAdminAccess
            ? AdminRole::orderBy('name')->get(['id', 'name'])
            : collect();
        // The selector edits hand-assigned roles only. Offering a checkbox for a grant that an
        // identity provider owns would accept a change and then silently restore it at the
        // user's next sign-in, so provider-owned grants are shown separately and read-only.
        $assignedRoleIds = $canManageAdminAccess
            ? DB::table('admin_role_user')->where('user_id', $user->id)->where('origin', 'manual')
                ->pluck('admin_role_id')->map(static fn ($id): int => (int) $id)->all()
            : [];
        $federatedRoles = $canManageAdminAccess
            ? DB::table('admin_role_user')
                ->join('admin_roles', 'admin_roles.id', '=', 'admin_role_user.admin_role_id')
                ->where('admin_role_user.user_id', $user->id)
                ->where('admin_role_user.origin', '!=', 'manual')
                ->orderBy('admin_roles.name')
                ->get(['admin_roles.name', 'admin_role_user.origin'])
            : collect();
        $isFederated = LdapIdentity::query()->where('user_id', $user->id)->exists()
            || UserThird::query()->where('user_id', $user->id)->exists();
        $hasActiveTotp = $user->hasActiveTotp();

        // What this account owns: devices and address books, each counted and (for the first
        // few) linked. Both queries are scoped by the operator's own visibility, so a delegated
        // user manager sees the count they are allowed to act on rather than a fleet total.
        $deviceCount = 0;
        $devices = collect();
        if ($request->user()->hasPermission('devices.view')) {
            $deviceQuery = $this->scope->scopeDevices(Device::query(), $request->user(), 'devices.view')
                ->where('user_id', $user->id);
            $deviceCount = (clone $deviceQuery)->count();
            $devices = $deviceQuery
                ->orderByDesc('last_online_at')
                ->limit(self::OWNED_PREVIEW)
                ->get(['id', 'rustdesk_id', 'hostname', 'alias', 'os', 'is_online', 'last_online_at']);
        }

        $addressBooks = collect();
        $addressBookPeerCount = 0;
        if ($request->user()->hasPermission('address_books.view')) {
            $addressBooks = $this->scope->scopeUserOwnedRecords(
                AddressBook::query(),
                $request->user(),
                'address_books.view',
            )
                ->where('user_id', $user->id)
                ->withCount('peers')
                ->orderByDesc('is_personal')
                ->orderBy('name')
                ->limit(self::OWNED_PREVIEW)
                ->get(['id', 'user_id', 'name', 'is_personal', 'is_shared']);
            $addressBookPeerCount = (int) $addressBooks->sum('peers_count');
        }

        // Everything "how does this account get in" in one place, for the security card. The
        // actions behind it live in UserSecurityController and need users.edit, so a view-only
        // visitor still sees the lists but no buttons.
        $security = [
            'canManage' => $canEdit,
            'sessionsInDatabase' => $this->security->sessionsAreStoredInDatabase(),
            'currentSessionId' => (string) $request->session()->getId(),
            'sessions' => $this->security->sessions($user),
            'tokens' => $this->security->tokens($user),
            'ldapIdentities' => $this->security->ldapIdentities($user),
            'ssoIdentities' => $this->security->ssoIdentities($user),
            'isProtected' => ProtectedAdministrator::isProtected($user),
        ];

        return view('admin.users.edit', compact(
            'user',
            'adminRoles',
            'assignedRoleIds',
            'federatedRoles',
            'canEdit',
            'canManageAdminAccess',
            'isFederated',
            'hasActiveTotp',
            'security',
            'deviceCount',
            'devices',
            'addressBooks',
            'addressBookPeerCount',
        ));
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->scope->authorizeUser($request->user(), $user, 'users.edit');
        $this->authorizePrivilegedAccountManagement($request, $user);
        $this->refuseProtectedAdministratorChanges($request, $user);
        $canManageAdminAccess = (bool) $request->user()->is_admin;
        $hasActiveTotp = $user->hasActiveTotp();

        $data = $request->validate([
            'email' => [
                Rule::requiredIf($request->input('login_verify') === User::LOGIN_VERIFY_EMAIL),
                'nullable',
                'email',
                'max:255',
            ],
            'display_name' => ['nullable', 'string', 'max:255'],
            'is_admin' => [Rule::prohibitedIf(! $canManageAdminAccess), 'nullable', 'boolean'],
            'status' => ['required', 'integer', Rule::in([User::STATUS_NORMAL, User::STATUS_DISABLED, User::STATUS_UNVERIFIED])],
            'force_sso' => ['nullable', 'boolean'],
            'login_verify' => $hasActiveTotp
                ? ['missing']
                : ['required', Rule::in([User::LOGIN_VERIFY_OFF, User::LOGIN_VERIFY_EMAIL])],
            'two_factor_enabled' => ['missing'],
            'two_factor_secret' => ['missing'],
            'two_factor_confirmed_at' => ['missing'],
            'two_factor_recovery_codes' => ['missing'],
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
            'note' => ['nullable', 'string', 'max:255'],
            'admin_role_ids' => [Rule::prohibitedIf(! $canManageAdminAccess), 'nullable', 'string'],
        ]);

        $data['force_sso'] = (bool) ($data['force_sso'] ?? false);
        $data['group_id'] = $data['group_id'] ?? null;
        unset(
            $data['admin_role_ids'],
            $data['two_factor_enabled'],
            $data['two_factor_secret'],
            $data['two_factor_confirmed_at'],
            $data['two_factor_recovery_codes'],
        );

        if (! $this->scope->isUnrestricted($request->user(), 'users.edit')) {
            if ($data['group_id'] === null) {
                abort(403, 'Scoped user managers cannot move users outside their assigned groups.');
            }
            $this->scope->authorizeUserGroup($request->user(), (int) $data['group_id'], 'users.edit');
        }

        if ($canManageAdminAccess) {
            $data['is_admin'] = (bool) ($data['is_admin'] ?? false);
        } else {
            unset($data['is_admin']);
        }

        $user = DB::transaction(function () use ($user, $data): User {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasActiveTotp()) {
                // Personal TOTP enrollment is owned by the account holder. A generic account
                // update may change surrounding profile fields, but never the factor policy.
                unset($data['login_verify']);
            } else {
                // Keep every inactive state canonical even if this row predates the repair
                // migration or a concurrent enrollment request has not committed yet.
                $data['two_factor_enabled'] = false;
                $data['two_factor_secret'] = null;
                $data['two_factor_confirmed_at'] = null;
                $data['two_factor_recovery_codes'] = null;
            }

            $locked->fill($data)->save();

            return $locked;
        });
        if ($canManageAdminAccess) {
            // Only hand-assigned grants are editable here. Grants owned by an identity provider
            // are reconciled at sign-in, so clearing one in this form would silently reappear at
            // the user's next login, which is worse than not offering the control at all.
            $this->syncManualRoles($user, $this->parseRoleIds($request->input('admin_role_ids')));
        }

        return response()->json([]);
    }

    /**
     * Parse the submitted CSV of admin-role ids into a clean, validated id list.
     *
     * @return array<int, int>
     */
    /**
     * Refuse the writes that would strip the break-glass account of its way back in.
     *
     * Reported as validation errors on the specific fields rather than a blanket 403, so the
     * console explains which change was rejected and why instead of appearing to fail at random.
     */
    private function refuseProtectedAdministratorChanges(Request $request, User $user): void
    {
        if (! ProtectedAdministrator::isProtected($user)) {
            return;
        }

        $refusals = [];

        if ($request->has('is_admin') && ! $request->boolean('is_admin')) {
            $refusals['is_admin'] = ProtectedAdministrator::REFUSALS['is_admin'];
        }

        if ($request->has('status') && (int) $request->input('status') !== User::STATUS_NORMAL) {
            $refusals['status'] = ProtectedAdministrator::REFUSALS['status'];
        }

        if ($request->boolean('force_sso')) {
            $refusals['force_sso'] = ProtectedAdministrator::REFUSALS['force_sso'];
        }

        if ($refusals !== []) {
            throw ValidationException::withMessages($refusals);
        }
    }

    private function parseRoleIds(?string $raw): array
    {
        $ids = array_values(array_filter(array_map(
            static fn ($v): int => (int) trim((string) $v),
            $raw === null || $raw === '' ? [] : explode(',', $raw)
        ), static fn (int $id): bool => $id > 0));

        if ($ids === []) {
            return [];
        }

        return AdminRole::whereIn('id', array_unique($ids))->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Replace the user's hand-assigned roles, leaving identity-provider grants alone.
     *
     * A plain sync() would delete federated grants too. They would return at the user's next
     * sign-in, so the console would appear to accept a change it silently discards.
     *
     * @param  list<int>  $roleIds
     */
    private function syncManualRoles(User $user, array $roleIds): void
    {
        $manual = DB::table('admin_role_user')
            ->where('user_id', $user->id)
            ->where('origin', 'manual')
            ->pluck('admin_role_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $federated = DB::table('admin_role_user')
            ->where('user_id', $user->id)
            ->where('origin', '!=', 'manual')
            ->pluck('admin_role_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        // A role already granted by a provider needs no duplicate manual row.
        $desired = array_values(array_diff(array_unique($roleIds), $federated));

        $remove = array_values(array_diff($manual, $desired));
        if ($remove !== []) {
            DB::table('admin_role_user')
                ->where('user_id', $user->id)
                ->where('origin', 'manual')
                ->whereIn('admin_role_id', $remove)
                ->delete();
        }

        foreach (array_diff($desired, $manual) as $roleId) {
            DB::table('admin_role_user')->insertOrIgnore([
                'admin_role_id' => $roleId,
                'user_id' => $user->id,
                'origin' => 'manual',
                'sso_role_mapping_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $user->unsetRelation('adminRoles');
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $this->scope->authorizeUser($request->user(), $user, 'users.edit');
        $this->authorizePrivilegedAccountManagement($request, $user);

        $data = $request->validate([
            'password' => AccountPasswordPolicy::rules(),
        ]);

        $selfReset = (int) $request->user()->id === (int) $user->id;
        $this->credentials->replacePassword($user, $data['password']);

        if ($selfReset) {
            Auth::logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['redirect' => route('admin.login')]);
        }

        return response()->json([]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->scope->authorizeUser($request->user(), $user, 'users.edit');
        $this->authorizePrivilegedAccountManagement($request, $user);

        if ($user->id === $request->user()->id) {
            return redirect()
                ->route('admin.users.index')
                ->with('status', 'You cannot delete your own account.');
        }

        if (ProtectedAdministrator::isProtected($user)) {
            return redirect()
                ->route('admin.users.index')
                ->with('status', ProtectedAdministrator::REFUSALS['delete']);
        }

        // Most credential rows carry no foreign key, so deleting the account alone would leave
        // tokens that authenticate nothing and devices pointing at a user id that no longer
        // exists. The confirmation dialog says what happens to them; this is that.
        $this->deleteAccounts([(int) $user->id]);

        return redirect()
            ->route('admin.users.index')
            ->with('status', 'User deleted. Their devices are now unassigned and their tokens revoked.');
    }

    /**
     * Delete accounts together with everything that pointed at them.
     *
     * The rows below have no foreign key to `users` (the schema predates them), so a bare
     * delete leaves live tokens for a missing account and devices holding an owner id that
     * resolves to nobody. Both single and bulk delete go through here so the dialog's list of
     * side effects is true whichever button was used.
     *
     * @param  list<int>  $ids
     * @return int Rows deleted.
     */
    private function deleteAccounts(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return (int) DB::transaction(function () use ($ids): int {
            AuthToken::query()
                ->whereIn('user_id', $ids)
                ->where('status', AuthToken::STATUS_ACTIVE)
                ->update(['status' => AuthToken::STATUS_REVOKED]);
            VerifyCode::query()->whereIn('user_id', $ids)->delete();
            DeployToken::query()->whereIn('user_id', $ids)->delete();
            StrategyAssignment::query()
                ->where('target_type', StrategyAssignment::TARGET_USER)
                ->whereIn('target_id', $ids)
                ->delete();
            Device::query()->whereIn('user_id', $ids)->update(['user_id' => null]);

            return User::query()->whereIn('id', $ids)->delete();
        });
    }

    /**
     * There is no delegated-role hierarchy that can safely compare two administrators.
     * See AdminScopeService::authorizePrivilegedAccount().
     */
    private function authorizePrivilegedAccountManagement(Request $request, User $user): void
    {
        $this->scope->authorizePrivilegedAccount($request->user(), $user);
    }
}
