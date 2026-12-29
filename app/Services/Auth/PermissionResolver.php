<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\User\Role;
use Illuminate\Support\Collection;

class PermissionResolver
{
    /** @var list<string> */
    public const EXPLICIT_ONLY_PERMISSIONS = [
        'catalog.ai_recategorize',
        'catalog.bulk_update_queue',
    ];

    public static function isExplicitOnly(string $permission): bool
    {
        return in_array($permission, self::EXPLICIT_ONLY_PERMISSIONS, true);
    }

    /** @return list<string> */
    public function resolve(User $user): array
    {
        return $this->resolveRoles($this->roles($user));
    }

    /** @return list<string> */
    public function resolveFresh(User $user): array
    {
        return $this->resolveRoles($user->roles()->with('permissions')->get());
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->roles()->where('is_super_admin', true)->exists();
    }

    /** @param Collection<int, Role> $roles */
    private function resolveRoles(Collection $roles): array
    {
        $directPermissions = $roles
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($roles->contains('is_super_admin', true)) {
            $explicitGranted = array_values(array_filter(
                $directPermissions,
                static fn (string $permission): bool => self::isExplicitOnly($permission),
            ));

            return array_values(array_unique(array_merge(['*'], $explicitGranted)));
        }

        return $directPermissions;
    }

    /** @return Collection<int, Role> */
    public function roles(User $user): Collection
    {
        $user->loadMissing('roles.permissions');

        return $user->roles;
    }

    /** @param list<string> $permissions */
    public function allowsAll(User $user, array $permissions): bool
    {
        if ($permissions === []) {
            return false;
        }

        $grantedPermissions = $this->resolveFresh($user);
        $hasWildcard = in_array('*', $grantedPermissions, true);

        return collect($permissions)->every(function (string $permission) use ($grantedPermissions, $hasWildcard): bool {
            if (self::isExplicitOnly($permission)) {
                return in_array($permission, $grantedPermissions, true);
            }

            return $hasWildcard || in_array($permission, $grantedPermissions, true);
        });
    }
}
