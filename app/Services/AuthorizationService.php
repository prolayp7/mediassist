<?php

namespace App\Services;

use App\Models\{PermissionModel,RoleModel};
use App\Exceptions\AuthorizationException;
use InvalidArgumentException;

class AuthorizationService
{
    private const SUPER_ADMIN_ROLE = 'super-admin';

    private RoleModel $roleModel;
    private PermissionModel $permissionModel;

    public function __construct(
        ?RoleModel $roleModel = null,
        ?PermissionModel $permissionModel = null
    ) {
        $this->roleModel = $roleModel ?? new RoleModel();
        $this->permissionModel = $permissionModel ?? new PermissionModel();
    }

    /**
     * Retrieve all roles assigned to a user.
     */
    public function getUserRoles(int $userId): array
    {
        $this->validateUserId($userId);

        $roles = $this->roleModel->getUserRoles($userId);

        return array_values(array_unique(
            array_filter(
                array_column($roles, 'slug'),
                static fn ($slug) => is_string($slug) && $slug !== ''
            )
        ));
    }

    /**
     * Retrieve all permissions assigned to a user.
     */
    public function getUserPermissions(int $userId): array
    {
        $this->validateUserId($userId);

        $permissions = $this->permissionModel
            ->getUserPermissions($userId);

        return array_values(array_unique(
            array_filter(
                array_column($permissions, 'slug'),
                static fn ($slug) => is_string($slug) && $slug !== ''
            )
        ));
    }

    /**
     * Check whether a user has a specific role.
     */
    public function hasRole(int $userId, string $role): bool
    {
        if (trim($role) === '') {
            return false;
        }

        return in_array(
            $role,
            $this->getUserRoles($userId),
            true
        );
    }

    /**
     * Check whether a user has the explicit Superadmin role.
     *
     * This must be used for knowledge-management operations; permission
     * inheritance alone is not sufficient for management authorization.
     */
    public function isSuperAdmin(int $userId): bool
    {
        return $this->hasRole(
            $userId,
            self::SUPER_ADMIN_ROLE
        );
    }

    /**
     * Require the explicit Superadmin role.
     *
     * @throws AuthorizationException
     */
    public function requireSuperAdmin(int $userId): void
    {
        if (! $this->isSuperAdmin($userId)) {
            throw new AuthorizationException(
                'Super Administrator authorization is required.'
            );
        }
    }

    /**
     * Check general knowledge query authorization.
     */
    public function canQueryKnowledge(int $userId): bool
    {
        return $this->hasPermission(
            $userId,
            'knowledge.query'
        );
    }

    /**
     * Check staff knowledge query authorization.
     *
     * Staff scope requires both general query and staff-query permission.
     */
    public function canQueryStaffKnowledge(int $userId): bool
    {
        return $this->hasAllPermissions(
            $userId,
            [
                'knowledge.query',
                'knowledge.query.staff',
            ]
        );
    }

    /**
     * Check whether a user has at least one of the supplied roles.
     */
    public function hasAnyRole(int $userId, array $roles): bool
    {
        if ($roles === []) {
            return false;
        }

        $userRoles = $this->getUserRoles($userId);

        return count(array_intersect($roles, $userRoles)) > 0;
    }

    /**
     * Check whether a user has a specific permission.
     *
     * Super administrators automatically have all permissions.
     */
    public function hasPermission(
        int $userId,
        string $permission
    ): bool {
        if (trim($permission) === '') {
            return false;
        }

        $roles = $this->getUserRoles($userId);

        if (in_array(self::SUPER_ADMIN_ROLE, $roles, true)) {
            return true;
        }

        return in_array(
            $permission,
            $this->getUserPermissions($userId),
            true
        );
    }

    /**
     * Check whether a user has at least one permission.
     */
    public function hasAnyPermission(
        int $userId,
        array $permissions
    ): bool {
        if ($permissions === []) {
            return false;
        }

        $roles = $this->getUserRoles($userId);

        if (in_array(self::SUPER_ADMIN_ROLE, $roles, true)) {
            return true;
        }

        $userPermissions = $this->getUserPermissions($userId);

        return count(
            array_intersect($permissions, $userPermissions)
        ) > 0;
    }

    /**
     * Check whether a user has all supplied permissions.
     */
    public function hasAllPermissions(
        int $userId,
        array $permissions
    ): bool {
        if ($permissions === []) {
            return false;
        }

        $roles = $this->getUserRoles($userId);

        if (in_array(self::SUPER_ADMIN_ROLE, $roles, true)) {
            return true;
        }

        $userPermissions = $this->getUserPermissions($userId);

        return count(
            array_diff($permissions, $userPermissions)
        ) === 0;
    }

    /**
     * Validate the supplied user ID.
     */
    private function validateUserId(int $userId): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid user ID is required.'
            );
        }
    }
}