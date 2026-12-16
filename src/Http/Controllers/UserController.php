<?php

namespace Treconyl\ApexMasterSeo\Http\Controllers;

use Treconyl\ApexMasterSeo\Support\Authorizer;
use Treconyl\ApexMasterSeo\Support\ModelSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use ReflectionMethod;

class UserController extends Controller
{
    public function __construct(private readonly Authorizer $auth) {}

    public function roles(Request $request): array
    {
        $this->auth->can($request, 'users:read');

        $roleModel = ModelSchema::optionalModel('role_model');
        if (! $roleModel) {
            return ['data' => []];
        }

        $hasSlug = ModelSchema::hasColumn($roleModel, 'slug');
        $hasDesc = ModelSchema::hasColumn($roleModel, 'description');

        $rows = ModelSchema::withoutTrashed($roleModel->newQueryWithoutScopes(), $roleModel)
            ->orderBy($roleModel->getKeyName())
            ->limit(200)
            ->get();

        return [
            'data' => $rows->map(fn (Model $r) => [
                'id' => $r->getKey(),
                'name' => $r->name ?? '',
                'slug' => $hasSlug ? ($r->slug ?? '') : Str::slug((string) ($r->name ?? '')),
                'description' => $hasDesc ? ($r->description ?? null) : null,
            ])->values()->all(),
        ];
    }

    public function index(Request $request): array
    {
        $this->auth->can($request, 'users:read');

        $userModel = $this->model();
        $query = ModelSchema::withoutTrashed($userModel->newQueryWithoutScopes(), $userModel);

        $type = ModelSchema::queryString($request, 'type');
        if ($type === 'staff' || $type === 'user') {
            $this->auth->applyStaffQuery($query, $userModel, $type === 'staff');
        }

        $statusCol = ModelSchema::col('user_columns', 'status');
        if ($statusCol && ModelSchema::hasColumn($userModel, $statusCol) && ($status = ModelSchema::queryString($request, 'status')) !== null) {
            $query->where($statusCol, $status);
        }

        if (($q = ModelSchema::queryString($request, 'q')) !== null) {
            ModelSchema::whereLike($query, $userModel, [
                ModelSchema::col('user_columns', 'name'),
                ModelSchema::col('user_columns', 'email'),
                ModelSchema::col('user_columns', 'username'),
                ModelSchema::col('user_columns', 'phone'),
            ], $q);
        }

        if (method_exists($userModel, 'roles')) {
            $query->with('roles');
        }

        $perPage = ModelSchema::queryInt($request, 'per_page', 20, 1, 100);
        $page = ModelSchema::queryInt($request, 'page', 1, 1, 100000);

        $paginator = $query->orderByDesc($userModel->getKeyName())->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => collect($paginator->items())->map(fn (Model $u) => $this->serialize($u))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    public function store(Request $request)
    {
        $this->requireAnyUserWrite($request);

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:8|max:255',
            'username' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:32',
            'status' => 'nullable|string|max:32',
            'type' => 'nullable|in:staff,user',
            'is_staff' => 'nullable',
            'role' => 'nullable|string|max:64',
            'roles' => 'nullable|array|max:100',
            'role_ids' => 'nullable|array|max:100',
            'role_ids.*' => 'required',
        ]);

        $wantsStaff = $this->requestsStaffOrRoles($data);
        $this->auth->can($request, $wantsStaff ? 'admins:manage' : 'users:write');

        $user = $this->model();
        $email = trim($data['email']);
        $emailCol = ModelSchema::col('user_columns', 'email') ?? 'email';
        if ($user->newQueryWithoutScopes()->where($emailCol, $email)->exists()) {
            return response()->json(['message' => 'Email already exists.', 'errors' => ['email' => ['Email already exists.']]], 422);
        }

        $phoneCol = ModelSchema::col('user_columns', 'phone');
        if (($data['phone'] ?? null) !== null && $data['phone'] !== '' && $phoneCol && ModelSchema::hasColumn($user, $phoneCol) && ModelSchema::hasUniqueColumn($user, $phoneCol)) {
            if ($user->newQueryWithoutScopes()->where($phoneCol, $data['phone'])->exists()) {
                return response()->json(['message' => 'Phone already exists.', 'errors' => ['phone' => ['Phone already exists.']]], 422);
            }
        }

        $payload = [
            'name' => $data['name'],
            'email' => $email,
            'password' => Hash::make($data['password']),
            'phone' => $data['phone'] ?? null,
            'status' => $data['status'] ?? config('apexseo.user_values.active', 'active'),
        ];

        $usernameCol = ModelSchema::col('user_columns', 'username');
        if ($usernameCol && ModelSchema::hasColumn($user, $usernameCol)) {
            $desiredUsername = ($data['username'] ?? null) ?: Str::before($email, '@');
            $payload['username'] = ModelSchema::uniqueSlug($user, $usernameCol, $desiredUsername, 'user', null, '_', 85);
        }

        $staffCol = ModelSchema::col('user_columns', 'is_staff');
        if ($staffCol && ModelSchema::hasColumn($user, $staffCol)) {
            $payload['is_staff'] = $this->auth->staffStorageValue($user, $staffCol, $wantsStaff);
        }

        $roleCol = ModelSchema::col('user_columns', 'role');
        if ($roleCol && ModelSchema::hasColumn($user, $roleCol)) {
            $assignedRole = $data['role'] ?? ($wantsStaff
                ? config('apexseo.user_values.default_staff_role', 'admin')
                : config('apexseo.user_values.default_customer_role', 'user'));
            $this->assertCanAssignRoleName($request->user(), $assignedRole);
            $payload['role'] = $assignedRole;
        }

        $roleIds = $this->resolveRoleIds($request->user(), $data['role_ids'] ?? null, $data['roles'] ?? null);

        try {
            $user->getConnection()->transaction(function () use ($user, $payload, $roleIds): void {
                ModelSchema::fillMapped($user, 'user_columns', $payload);
                $user->save();
                if ($roleIds !== null && method_exists($user, 'roles')) {
                    $user->roles()->sync($roleIds);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'A user with the same email, username, or phone already exists.'], 422);
        }

        if ($roleIds !== null && method_exists($user, 'roles')) {
            $this->flushPermissionCache($user);
        }
        if (method_exists($user, 'roles')) {
            $user->load('roles');
        }

        return response()->json($this->serialize($user), 201);
    }

    public function update(Request $request, string $id)
    {
        $this->requireAnyUserWrite($request);
        $user = $this->liveOrFail($id);

        $input = $request->all();
        $touchesPrivilege = array_key_exists('type', $input)
            || array_key_exists('is_staff', $input)
            || array_key_exists('role', $input)
            || array_key_exists('roles', $input)
            || array_key_exists('role_ids', $input);

        $needAdminManage = $this->auth->isStaff($user) || $touchesPrivilege;
        if (! $this->auth->hasAbility($request, $needAdminManage ? 'admins:manage' : 'users:write')) {
            abort(403, 'You are not allowed to modify this account.');
        }
        $this->assertCanManageTarget($request, $user);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|max:255',
            'username' => 'sometimes|required|string|max:100',
            'phone' => 'sometimes|nullable|string|max:32',
            'status' => 'sometimes|required|string|max:32',
            'type' => 'sometimes|required|in:staff,user',
            'is_staff' => 'sometimes',
            'role' => 'sometimes|required|string|max:64',
            'roles' => 'sometimes|array|max:100',
            'role_ids' => 'sometimes|array|max:100',
            'role_ids.*' => 'required',
        ]);

        // Prevent locking oneself out by deactivating or demoting own account.
        $isSelf = (string) $user->getKey() === (string) $request->user()->getKey();
        $activeVal = ModelSchema::unwrap(config('apexseo.user_values.active', 'active'));
        if ($isSelf && array_key_exists('status', $data) && Str::lower(trim((string) $data['status'])) !== Str::lower(trim((string) $activeVal))) {
            return response()->json(['message' => 'Cannot deactivate your own account.'], 422);
        }

        if (array_key_exists('email', $data)) {
            $data['email'] = trim($data['email']);
            $emailCol = ModelSchema::col('user_columns', 'email') ?? 'email';
            if ($user->newQueryWithoutScopes()->where($emailCol, $data['email'])->whereKeyNot($user->getKey())->exists()) {
                return response()->json(['message' => 'Email already exists.', 'errors' => ['email' => ['Email already exists.']]], 422);
            }
        }

        $usernameCol = ModelSchema::col('user_columns', 'username');
        if (array_key_exists('username', $data) && $usernameCol && ModelSchema::hasColumn($user, $usernameCol)) {
            if ($user->newQueryWithoutScopes()->where($usernameCol, $data['username'])->whereKeyNot($user->getKey())->exists()) {
                return response()->json(['message' => 'Username already exists.', 'errors' => ['username' => ['Username already exists.']]], 422);
            }
        }

        $phoneCol = ModelSchema::col('user_columns', 'phone');
        if (array_key_exists('phone', $data) && $data['phone'] !== null && $data['phone'] !== '' && $phoneCol && ModelSchema::hasColumn($user, $phoneCol) && ModelSchema::hasUniqueColumn($user, $phoneCol)) {
            if ($user->newQueryWithoutScopes()->where($phoneCol, $data['phone'])->whereKeyNot($user->getKey())->exists()) {
                return response()->json(['message' => 'Phone already exists.', 'errors' => ['phone' => ['Phone already exists.']]], 422);
            }
        }

        $payload = [];
        foreach (['name', 'email', 'username', 'phone', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }

        if (array_key_exists('type', $data) || array_key_exists('is_staff', $data)) {
            $targetStaff = ($data['type'] ?? null) === 'staff'
                || $this->auth->isStaffValue($data['is_staff'] ?? null);

            if ($isSelf && ! $targetStaff) {
                return response()->json(['message' => 'Cannot demote your own staff account.'], 422);
            }
            $staffCol = ModelSchema::col('user_columns', 'is_staff');
            $roleCol = ModelSchema::col('user_columns', 'role');
            if ($staffCol && ModelSchema::hasColumn($user, $staffCol)) {
                $payload['is_staff'] = $this->auth->staffStorageValue($user, $staffCol, $targetStaff);
                if (! $targetStaff && ! array_key_exists('role', $data) && $roleCol && ModelSchema::hasColumn($user, $roleCol)) {
                    $payload['role'] = config('apexseo.user_values.default_customer_role', 'user');
                }
            } elseif (! array_key_exists('role', $data) && $roleCol && ModelSchema::hasColumn($user, $roleCol)) {
                $payload['role'] = $targetStaff
                    ? config('apexseo.user_values.default_staff_role', 'admin')
                    : config('apexseo.user_values.default_customer_role', 'user');
            }
        }

        if (array_key_exists('role', $data)) {
            if ($isSelf && ! in_array(Str::lower(trim($data['role'])), $this->auth->adminRoles(), true)) {
                return response()->json(['message' => 'Cannot demote your own staff account.'], 422);
            }
            $this->assertCanAssignRoleName($request->user(), $data['role']);
            $payload['role'] = $data['role'];
        }

        $roleIds = (array_key_exists('role_ids', $data) || array_key_exists('roles', $data))
            ? $this->resolveRoleIds($request->user(), $data['role_ids'] ?? null, $data['roles'] ?? null)
            : null;

        if ($isSelf && $roleIds !== null && $roleIds === [] && method_exists($user, 'roles')) {
            return response()->json(['message' => 'Cannot remove all roles from your own account.'], 422);
        }

        $wasActive = $this->auth->active($user);
        $wasStaff = $this->auth->isStaff($user);
        $wasSuperAdmin = $this->auth->isSuperAdmin($user);

        try {
            $user->getConnection()->transaction(function () use ($user, $payload, $roleIds, $wasActive, $wasStaff, $wasSuperAdmin): void {
                ModelSchema::fillMapped($user, 'user_columns', $payload);
                $user->save();
                if ($roleIds !== null && method_exists($user, 'roles')) {
                    $user->roles()->sync($roleIds);
                    $user->unsetRelation('roles');
                }

                $deactivated = $wasActive && ! $this->auth->active($user);
                $demoted = ($wasStaff && ! $this->auth->isStaff($user))
                    || ($wasSuperAdmin && ! $this->auth->isSuperAdmin($user));
                if ($deactivated || $demoted) {
                    $this->revokeSessions($user);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => 'A user with the same email, username, or phone already exists.'], 422);
        }

        if ($roleIds !== null && method_exists($user, 'roles')) {
            $this->flushPermissionCache($user);
        }
        if (method_exists($user, 'roles')) {
            $user->load('roles');
        }

        return $this->serialize($user);
    }

    public function resetPassword(Request $request, string $id): array
    {
        $this->requireAnyUserWrite($request);
        $user = $this->liveOrFail($id);

        $need = $this->auth->isStaff($user) ? 'admins:manage' : 'users:write';
        if (! $this->auth->hasAbility($request, $need)) {
            abort(403, 'You are not allowed to modify this account.');
        }
        $this->assertCanManageTarget($request, $user);

        $data = $request->validate([
            'password' => 'required|string|min:8|max:255',
            'revoke_tokens' => 'sometimes|boolean',
        ]);

        $pwCol = ModelSchema::col('user_columns', 'password') ?? 'password';
        $updates = [$pwCol => Hash::make($data['password'])];
        if (ModelSchema::hasColumn($user, 'remember_token')) {
            $updates['remember_token'] = Str::random(60);
        }
        $user->forceFill($updates)->save();

        $revoked = 0;
        if (($data['revoke_tokens'] ?? true) && method_exists($user, 'tokens')) {
            $keepTokenId = (string) $user->getKey() === (string) $request->user()->getKey()
                ? $request->user()->currentAccessToken()?->getKey()
                : null;
            $revoked = $this->revokeTokens($user, $keepTokenId);
        }

        return [
            'ok' => true,
            'user_id' => $user->getKey(),
            'tokens_revoked' => $revoked,
        ];
    }

    private function requireAnyUserWrite(Request $request): void
    {
        $this->auth->requireToken($request);
        abort_unless(
            $this->auth->hasAbility($request, 'users:write') || $this->auth->hasAbility($request, 'admins:manage'),
            403,
            'This account cannot manage users.'
        );
    }

    private function assertCanManageTarget(Request $request, Model $target): void
    {
        if ($this->auth->isSuperAdmin($target) && ! $this->auth->isSuperAdmin($request->user())) {
            abort(403, 'You are not allowed to modify this account.');
        }
    }

    private function revokeSessions(Model $user, mixed $keepTokenId = null): int
    {
        if (ModelSchema::hasColumn($user, 'remember_token')) {
            $user->forceFill(['remember_token' => Str::random(60)])->save();
        }

        return $this->revokeTokens($user, $keepTokenId);
    }

    private function revokeTokens(Model $user, mixed $keepTokenId = null): int
    {
        if (! method_exists($user, 'tokens')) {
            return 0;
        }
        $q = $user->tokens();
        if ($keepTokenId !== null) {
            $q->whereKeyNot($keepTokenId);
        }

        return (int) $q->delete();
    }

    private function requestsStaffOrRoles(array $data): bool
    {
        $defaultCustomer = Str::lower(trim((string) config('apexseo.user_values.default_customer_role', 'user')));
        $explicitRole = isset($data['role']) && is_string($data['role']) ? Str::lower(trim($data['role'])) : '';

        return ($data['type'] ?? null) === 'staff'
            || $this->auth->isStaffValue($data['is_staff'] ?? null)
            || ($explicitRole !== '' && $explicitRole !== $defaultCustomer)
            || ! empty($data['roles'])
            || ! empty($data['role_ids']);
    }

    private function assertCanAssignRoleName(mixed $actor, string $roleName): void
    {
        if (in_array(Str::lower(trim($roleName)), $this->auth->superAdminRoles(), true) && ! $this->auth->isSuperAdmin($actor)) {
            abort(403, 'Only a super-admin can assign the super-admin role.');
        }
    }

    /** @return list<int|string>|null */
    private function resolveRoleIds(mixed $actor, ?array $roleIds, ?array $rolesInput): ?array
    {
        if ($roleIds === null && $rolesInput === null) {
            return null;
        }

        $roleModel = ModelSchema::optionalModel('role_model');
        if (! $roleModel) {
            return [];
        }

        $intPk = $roleModel->getKeyType() === 'int';
        $wantIds = [];
        $wantNames = [];

        foreach ((array) $roleIds as $id) {
            abort_unless(ModelSchema::isValidKey($roleModel, $id), 422, 'Invalid role ID.');
            $wantIds[] = $intPk ? (int) $id : (string) $id;
        }
        foreach ((array) $rolesInput as $item) {
            if (is_int($item) || (is_string($item) && $intPk && ctype_digit($item))) {
                abort_unless(ModelSchema::isValidKey($roleModel, $item), 422, 'Invalid role ID.');
                $wantIds[] = (int) $item;
            } elseif (is_string($item) && trim($item) !== '') {
                $wantNames[] = trim($item);
            } else {
                abort(422, 'Invalid role identifier.');
            }
        }

        $wantIds = array_values(array_unique($wantIds));
        $wantNames = array_values(array_unique($wantNames));
        if ($wantIds === [] && $wantNames === []) {
            return [];
        }

        $hasSlug = ModelSchema::hasColumn($roleModel, 'slug');
        $hasName = ModelSchema::hasColumn($roleModel, 'name');
        $keyName = $roleModel->getKeyName();
        $found = ModelSchema::withoutTrashed($roleModel->newQueryWithoutScopes(), $roleModel)
            ->where(function ($q) use ($keyName, $wantIds, $wantNames, $hasSlug, $hasName) {
                if ($wantIds !== []) {
                    $q->orWhereIn($keyName, $wantIds);
                }
                if ($wantNames !== []) {
                    if ($hasSlug) {
                        $q->orWhereIn('slug', $wantNames);
                    }
                    if ($hasName) {
                        $q->orWhereIn('name', $wantNames);
                    }
                }
            })
            ->get();

        $byId = [];
        $bySlug = [];
        $byName = [];
        foreach ($found as $r) {
            $byId[(string) $r->getKey()] = $r;
            if ($hasSlug && is_string($r->slug ?? null) && $r->slug !== '') {
                $bySlug[Str::lower($r->slug)] = $r;
            }
            if (is_string($r->name ?? null) && $r->name !== '') {
                $byName[Str::lower($r->name)] = $r;
            }
        }

        $matched = [];
        foreach ($wantIds as $id) {
            $role = $byId[(string) $id] ?? null;
            abort_unless($role !== null, 422, 'One or more roles do not exist.');
            $matched[(string) $role->getKey()] = $role;
        }
        foreach ($wantNames as $name) {
            $key = Str::lower($name);
            $role = $bySlug[$key] ?? $byName[$key] ?? null;
            abort_unless($role !== null, 422, "Unknown role: {$name}.");
            $matched[(string) $role->getKey()] = $role;
        }

        foreach ($matched as $role) {
            foreach ([$hasSlug ? ($role->slug ?? null) : null, $role->name ?? null] as $candidate) {
                $candidate = ModelSchema::unwrap($candidate);
                if (is_string($candidate) && $candidate !== '') {
                    $this->assertCanAssignRoleName($actor, $candidate);
                }
            }
        }

        return array_values(array_map(fn (Model $r) => $r->getKey(), $matched));
    }

    private function flushPermissionCache(Model $user): void
    {
        if (method_exists($user, 'forgetPermissionCache')) {
            $ref = new ReflectionMethod($user, 'forgetPermissionCache');
            if ($ref->isPublic() && ! $ref->isStatic() && $ref->getNumberOfRequiredParameters() === 0) {
                $user->forgetPermissionCache();
            }
        }
        $class = get_class($user);
        if (! method_exists($class, 'flushPermissionCache')) {
            return;
        }
        $ref = new ReflectionMethod($class, 'flushPermissionCache');
        if (! $ref->isPublic() || ! $ref->isStatic()) {
            return;
        }
        $ref->getNumberOfRequiredParameters() === 0
            ? $class::flushPermissionCache()
            : $class::flushPermissionCache($user->getKey());
    }

    private function model(): Model
    {
        return ModelSchema::modelInstance('user_model', 'User');
    }

    private function liveOrFail(string $id): Model
    {
        $user = ModelSchema::findLive($this->model(), $id);
        abort_unless($user, 404, 'User not found.');

        return $user;
    }

    private function serialize(Model $u): array
    {
        $get = fn (string $field) => ModelSchema::scalarAttr($u, ModelSchema::col('user_columns', $field));
        $isStaff = $this->auth->isStaff($u);

        $roles = [];
        if (method_exists($u, 'roles')) {
            $loaded = $u->relationLoaded('roles') ? $u->roles : $u->roles()->get();
            $roles = $loaded->map(fn (Model $r) => [
                'id' => $r->getKey(),
                'name' => $r->name ?? '',
                'slug' => $r->slug ?? Str::slug((string) ($r->name ?? '')),
            ])->values()->all();
        }

        return [
            'id' => $u->getKey(),
            'name' => $get('name'),
            'username' => $get('username'),
            'email' => $get('email'),
            'phone' => $get('phone'),
            'status' => $get('status'),
            'type' => $isStaff ? 'staff' : 'user',
            'is_staff' => $isStaff,
            'role' => $get('role'),
            'roles' => $roles,
            'email_verified_at' => ModelSchema::formatDate($u->email_verified_at ?? null),
            'created_at' => ModelSchema::formatDate($u->created_at),
            'updated_at' => ModelSchema::formatDate($u->updated_at),
        ];
    }
}
