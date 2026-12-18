<?php

namespace Treconyl\ApexMasterSeo\Support;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class Authorizer
{
    public const MODULES = ['posts', 'categories', 'content', 'users', 'settings', 'seo', 'media', 'preview', 'mcp', 'cloud_token'];

    /** Name of the scoped token the app hands to its cloud publisher. */
    public const CLOUD_TOKEN = 'ApexSEO Cloud';

    /** Resolve the ApexSEO connector role for $user, or null (deny by default). */
    public function role(mixed $user): ?string
    {
        if (! $user) {
            return null;
        }

        if ($users = config('apexseo.users')) {
            $emailCol = ModelSchema::col('user_columns', 'email') ?? 'email';
            $email = $user instanceof Model
                ? (ModelSchema::scalarAttr($user, $emailCol) ?? $user->email ?? '')
                : ($user->email ?? '');
            $role = array_change_key_case($users, CASE_LOWER)[Str::lower(trim((string) $email))] ?? null;
        } elseif ($resolver = config('apexseo.role_resolver')) {
            $role = is_callable($resolver) ? $resolver($user) : app($resolver)($user);
        } elseif (Gate::has('apexseo-login')) {
            $role = Gate::forUser($user)->raw('apexseo-login');
            $role = $role === true ? 'admin' : $role; // a Gate::before super-admin answers true for every ability
        } else {
            return null;
        }

        $role = ModelSchema::unwrap($role);

        return is_string($role) && $role !== '' && ! empty(config("apexseo.abilities.{$role}")) ? $role : null;
    }

    public function verified(mixed $user): bool
    {
        return ! $user instanceof MustVerifyEmail || $user->hasVerifiedEmail();
    }

    public function active(mixed $user): bool
    {
        if (! $user || ($user instanceof Model && ModelSchema::isTrashed($user))) {
            return false;
        }
        if (method_exists($user, 'isActive')) {
            return (bool) $user->isActive();
        }
        $col = ModelSchema::col('user_columns', 'status');
        if ($user instanceof Model && ModelSchema::hasColumn($user, $col)) {
            $val = ModelSchema::scalarAttr($user, $col);
            if ($val === null) {
                return (bool) config('apexseo.allow_null_status', false);
            }
            $activeVal = ModelSchema::unwrap(config('apexseo.user_values.active', 'active'));
            if (is_bool($activeVal)) {
                return (bool) $val === $activeVal;
            }
            if (is_int($activeVal)) {
                return (is_numeric($val) || is_bool($val)) && (int) $val === $activeVal;
            }
            if (is_string($val) && is_string($activeVal)) {
                return Str::lower(trim($val)) === Str::lower(trim($activeVal));
            }

            return $val === $activeVal;
        }

        return true;
    }

    /** @return list<string> */
    public function adminRoles(): array
    {
        $roles = array_merge(
            (array) config('apexseo.user_values.admin_roles', ['super-admin', 'superadmin', 'admin', 'editor']),
            (array) config('apexseo.user_values.super_admin_roles', ['super-admin', 'superadmin']),
        );

        return array_values(array_unique(array_filter(array_map(
            fn ($r) => is_scalar($r) ? Str::lower(trim((string) $r)) : '',
            $roles
        ))));
    }

    /** @return list<string> */
    public function superAdminRoles(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($r) => is_scalar($r) ? Str::lower(trim((string) $r)) : '',
            (array) config('apexseo.user_values.super_admin_roles', ['super-admin', 'superadmin'])
        ))));
    }

    public function isStaffValue(mixed $val): bool
    {
        $val = ModelSchema::unwrap($val);
        if ($val === true || $val === 1 || $val === '1') {
            return true;
        }
        if ($val === false || $val === 0 || $val === '0' || $val === null) {
            return false;
        }
        if (is_string($val) && Str::lower(trim($val)) === 'true') {
            return true;
        }
        $staffVal = ModelSchema::unwrap(config('apexseo.user_values.staff', 'staff'));
        if (is_string($val) && is_string($staffVal)) {
            return Str::lower(trim($val)) === Str::lower(trim($staffVal));
        }

        return $val === $staffVal;
    }

    public function isBooleanStaffColumn(Model $user, string $staffCol): bool
    {
        $cfgStaff = ModelSchema::unwrap(config('apexseo.user_values.staff', 'staff'));
        if (is_bool($cfgStaff) || is_int($cfgStaff)) {
            return true;
        }
        $cast = $user->getCasts()[$staffCol] ?? null;
        if (is_string($cast) && in_array(Str::lower($cast), ['bool', 'boolean', 'int', 'integer'], true)) {
            return true;
        }

        return ModelSchema::isBooleanOrIntColumn($user, $staffCol);
    }

    public function staffStorageValue(Model $user, string $staffCol, bool $isStaff): mixed
    {
        if ($this->isBooleanStaffColumn($user, $staffCol)) {
            $cfg = ModelSchema::unwrap(config($isStaff ? 'apexseo.user_values.staff' : 'apexseo.user_values.user'));
            if (is_bool($cfg) || is_int($cfg)) {
                return $cfg;
            }

            return $isStaff;
        }

        return $isStaff
            ? config('apexseo.user_values.staff', 'staff')
            : config('apexseo.user_values.user', 'user');
    }

    public function applyStaffQuery(Builder $query, Model $userModel, bool $wantStaff): bool
    {
        $staffCol = ModelSchema::col('user_columns', 'is_staff');
        if ($staffCol && ModelSchema::hasColumn($userModel, $staffCol)) {
            $val = $this->staffStorageValue($userModel, $staffCol, $wantStaff);
            if ($wantStaff) {
                $query->where($staffCol, $val);
            } else {
                $query->where(fn ($q) => $q->where($staffCol, $val)->orWhereNull($staffCol));
            }

            return true;
        }

        $roleCol = ModelSchema::col('user_columns', 'role');
        if ($roleCol && ModelSchema::hasColumn($userModel, $roleCol)) {
            $adminRoles = $this->adminRoles();
            if ($adminRoles === []) {
                if ($wantStaff) {
                    $query->whereRaw('1 = 0');
                }

                return true;
            }
            $wrapped = $userModel->getConnection()->getQueryGrammar()->wrap($roleCol);
            $placeholders = implode(', ', array_fill(0, count($adminRoles), '?'));
            if ($wantStaff) {
                $query->whereRaw("LOWER({$wrapped}) IN ({$placeholders})", $adminRoles);
            } else {
                $query->where(fn ($q) => $q->whereNull($roleCol)->orWhereRaw("LOWER({$wrapped}) NOT IN ({$placeholders})", $adminRoles));
            }

            return true;
        }

        return false;
    }

    public function isStaff(mixed $user): bool
    {
        if (! $user) {
            return false;
        }
        if (method_exists($user, 'isStaff')) {
            return (bool) $user->isStaff();
        }
        if (method_exists($user, 'canAccessAdmin')) {
            return (bool) $user->canAccessAdmin();
        }
        if ($user instanceof Model) {
            $staffCol = ModelSchema::col('user_columns', 'is_staff');
            if (ModelSchema::hasColumn($user, $staffCol) && $this->isStaffValue($user->getAttribute($staffCol))) {
                return true;
            }
            $roleCol = ModelSchema::col('user_columns', 'role');
            $role = ModelSchema::scalarAttr($user, $roleCol);
            if (is_string($role) && in_array(Str::lower(trim($role)), $this->adminRoles(), true)) {
                return true;
            }
        }

        return false;
    }

    /** True when the user has staff access, or the User schema has no staff distinction. */
    public function staffAllowed(mixed $user): bool
    {
        if (! config('apexseo.require_staff', true)) {
            return true;
        }
        if (method_exists($user, 'isStaff') || method_exists($user, 'canAccessAdmin')) {
            return $this->isStaff($user);
        }
        if ($user instanceof Model) {
            $staffCol = ModelSchema::col('user_columns', 'is_staff');
            $roleCol = ModelSchema::col('user_columns', 'role');
            if (ModelSchema::hasColumn($user, $staffCol) || ModelSchema::hasColumn($user, $roleCol)) {
                return $this->isStaff($user);
            }
        }

        return true;
    }

    public function isSuperAdmin(mixed $user): bool
    {
        if (! $user) {
            return false;
        }
        if (method_exists($user, 'isSuperAdmin')) {
            return (bool) $user->isSuperAdmin();
        }
        $superRoles = $this->superAdminRoles();
        if ($user instanceof Model) {
            $roleCol = ModelSchema::col('user_columns', 'role');
            $role = ModelSchema::scalarAttr($user, $roleCol);
            if (is_string($role) && in_array(Str::lower(trim($role)), $superRoles, true)) {
                return true;
            }
        }

        if (method_exists($user, 'roles')) {
            $roles = $user->relationLoaded('roles') ? $user->roles : $user->roles()->get();
            foreach ($roles as $r) {
                foreach ([$r->slug ?? null, $r->name ?? null] as $candidate) {
                    $candidate = ModelSchema::unwrap($candidate);
                    if (is_string($candidate) && in_array(Str::lower(trim($candidate)), $superRoles, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    public function userRoleSlugs(mixed $user): array
    {
        if (! $user || ! method_exists($user, 'roles')) {
            return [];
        }
        $roles = $user->relationLoaded('roles') ? $user->roles : $user->roles()->get();

        return $roles->map(fn ($r) => (string) (ModelSchema::unwrap($r->slug ?? $r->name ?? '') ?? ''))->filter()->values()->all();
    }

    public function eligible(mixed $user): bool
    {
        if (! $user || ($user instanceof Model && ModelSchema::isTrashed($user))) {
            return false;
        }

        return $this->active($user) && $this->verified($user) && $this->staffAllowed($user);
    }

    /** Require a real Sanctum PersonalAccessToken (never a session cookie) for an active, eligible user with a live role. */
    public function requireToken(Request $request): string
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $role = $this->role($user);

        abort_unless(
            $user && $this->tokenPermitted($token) && $role && $this->eligible($user),
            403,
            'This account cannot use ApexSEO.'
        );

        return $role;
    }

    public function isCloudToken(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->name === self::CLOUD_TOKEN;
    }

    /** Require token + live role + specific ability. */
    public function can(Request $request, string $ability): void
    {
        $role = $this->requireToken($request);
        $user = $request->user();
        $roleAbilities = (array) config("apexseo.abilities.{$role}", []);

        abort_unless(
            $user->tokenCan($ability) && in_array($ability, $roleAbilities, true),
            403,
            "This account lacks {$ability}."
        );
    }

    public function hasAbility(Request $request, string $ability): bool
    {
        $user = $request->user();
        if (! $user || ! $this->tokenPermitted($user->currentAccessToken()) || ! $this->eligible($user)) {
            return false;
        }
        $role = $this->role($user);

        return $role !== null
            && $user->tokenCan($ability)
            && in_array($ability, (array) config("apexseo.abilities.{$role}", []), true);
    }

    /** @return list<string> */
    public function effectiveAbilities(Request $request, string $role): array
    {
        $user = $request->user();
        if (! $user || ! $this->tokenPermitted($user->currentAccessToken())) {
            return [];
        }
        $roleAbilities = array_values((array) config("apexseo.abilities.{$role}", []));

        return array_values(array_filter($roleAbilities, fn (string $a) => $user->tokenCan($a)));
    }

    private function tokenPermitted(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken
            && (config('apexseo.allow_wildcard_tokens', true) || ! in_array('*', (array) $token->abilities, true));
    }
}
