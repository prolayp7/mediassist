<?php

namespace App\Services;

use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Models\UserModel;

class AuthenticationService
{
    private UserModel $userModel;
    private RoleModel $roleModel;
    private PermissionModel $permissionModel;

    public function __construct(
        ?UserModel $userModel = null,
        ?RoleModel $roleModel = null,
        ?PermissionModel $permissionModel = null
    ) {
        $this->userModel = $userModel ?? new UserModel();
        $this->roleModel = $roleModel ?? new RoleModel();
        $this->permissionModel = $permissionModel ?? new PermissionModel();
    }

    /**
     * Authenticate a user using email and password.Returns authenticated user details or null when the credentials are invalid.
     */
    public function authenticate(
        string $email,
        string $password
    ): ?array {
        $email = strtolower(trim($email));

        if ($email === '' || $password === '') {
            return null;
        }

        // Only active users are allowed to authenticate.
        $user = $this->userModel->findActiveByEmail($email);

        if ($user === null) {
            return null;
        }

        // Verify the submitted password against the stored hash.
        if (!password_verify($password, $user['password_hash'])) {
            return null;
        }

        $userId = (int) $user['id'];

        // Retrieve the user's roles.
        $roles = $this->roleModel->getUserRoles($userId);

        // Retrieve all permissions inherited through assigned roles.
        $permissions = $this->permissionModel
            ->getUserPermissions($userId);

        // Retrieve safe user information without password_hash.
        $publicUser = $this->userModel->findPublicById($userId);

        if ($publicUser === null) {
            return null;
        }

        return [
            'user' => $publicUser,
            'roles' => $roles,
            'permissions' => $permissions,
        ];
    }
}