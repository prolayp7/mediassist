<?php

namespace App\Services;

use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Models\UserModel;
use App\Services\RefreshTokenService;

class AuthenticationService
{
    private UserModel $userModel;
    private RoleModel $roleModel;
    private PermissionModel $permissionModel;
    private JwtService $jwtService;
    private RefreshTokenService $refreshTokenService;

    public function __construct(
        UserModel $userModel,
        RoleModel $roleModel,
        PermissionModel $permissionModel,
        JwtService $jwtService,
        RefreshTokenService $refreshTokenService
    ) {
        $this->userModel = $userModel ?? new UserModel();
        $this->roleModel = $roleModel ?? new RoleModel();
        $this->permissionModel = $permissionModel ?? new PermissionModel();
        $this->jwtService = $jwtService ?? new JwtService();
        $this->refreshTokenService = $refreshTokenService ?? new RefreshTokenService();
    }

    /**
     * Authenticate a user and generate an access token.
     *
     * @return array|null
     */
    public function authenticate(string $email,string $password,array $context = []): ?array {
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
        $accessToken = $this->jwtService->generateAccessToken($userId);

        $refreshToken = $this->refreshTokenService->issue(
            (int) $user['id'],
            [
                'ip_address' => $context['ip_address'] ?? null,
                'user_agent' => $context['user_agent'] ?? null,
            ]
        );

        return [
            'user' => $publicUser,
            'roles' => $roleSlugs,
            'permissions' => $permissionSlugs,

            'access_token' => $accessToken['access_token'],
            'token_type' => $accessToken['token_type'],
            'access_token_expires_in' => $accessToken['expires_in'],
            'access_token_expires_at' => $accessToken['expires_at'],

            'refresh_token' => $refreshToken['refresh_token'],
            'refresh_token_expires_at' => $refreshToken['expires_at'],
        ];
    }


    /**
     * Refresh an authenticated session using a refresh token.
     */
    public function refresh(
        string $rawRefreshToken,
        array $context = []
    ): ?array {
        if (trim($rawRefreshToken) === '') {
            return null;
        }

        // Rotate the existing refresh token.
        $rotatedToken = $this->refreshTokenService->rotate(
            $rawRefreshToken,
            [
                'ip_address' => $context['ip_address'] ?? null,
                'user_agent' => $context['user_agent'] ?? null,
            ]
        );

        if ($rotatedToken === null) {
            return null;
        }

        $userId = (int) $rotatedToken['user_id'];

        // Retrieve safe user information.
        $publicUser = $this->userModel->findPublicById($userId);

        // Revoke the token family if the account is no longer active.
        if ($publicUser === null || $publicUser['status'] !== 'active') {
            $this->refreshTokenService->revokeFamily(
                $rotatedToken['family_id']
            );

            return null;
        }

        // Generate a new access token.
        $accessToken = $this->jwtService->generateAccessToken($userId);

        return [
            'user' => $publicUser,
            'access_token' => $accessToken['access_token'],
            'token_type' => $accessToken['token_type'],
            'access_token_expires_in' => $accessToken['expires_in'],
            'access_token_expires_at' => $accessToken['expires_at'],
            'refresh_token' => $rotatedToken['refresh_token'],
            'refresh_token_expires_at' => $rotatedToken['expires_at'],
        ];
    }
}