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
    private JwtService $jwtService;

    public function __construct(
        ?UserModel $userModel = null,
        ?RoleModel $roleModel = null,
        ?PermissionModel $permissionModel = null,
        ?JwtService $jwtService = null
    ) {
        $this->userModel = $userModel ?? new UserModel();
        $this->roleModel = $roleModel ?? new RoleModel();
        $this->permissionModel = $permissionModel ?? new PermissionModel();
        $this->jwtService = $jwtService ?? new JwtService();
    }

    /**
     * Authenticate a user and generate an access token.
     *
     * @return array|null
     */
    public function authenticate(string $email,string $password): ?array {
        $email = strtolower(trim($email));

        if ($email === '' || $password === '') {
            return null;
        }

        // Retrieve an active user.
        $user = $this->userModel->findActiveByEmail($email);

        if ($user === null) {
            return null;
        }

        // Verify the submitted password.
        if (!password_verify($password, $user['password_hash'])) {
            return null;
        }

        $userId = (int) $user['id'];

        // Retrieve assigned roles and permissions.
        $roles = $this->roleModel->getUserRoles($userId);

        $permissions = $this->permissionModel
            ->getUserPermissions($userId);

        // Retrieve safe user information.
        $publicUser = $this->userModel->findPublicById($userId);

        if ($publicUser === null) {
            return null;
        }

        // Extract role slugs.
        $roleSlugs = array_values(array_unique(
            array_column($roles, 'slug')
        ));

        // Extract permission slugs.
        $permissionSlugs = array_values(array_unique(
            array_column($permissions, 'slug')
        ));

        // Generate JWT access token.
        $token = $this->jwtService->generateAccessToken($userId);

        return [
            'user' => $publicUser,
            'roles' => $roleSlugs,
            'permissions' => $permissionSlugs,
            'token' => $token,
        ];
    }
}