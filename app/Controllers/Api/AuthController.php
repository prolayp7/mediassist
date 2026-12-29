<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\{
    UserModel,
    RoleModel,
    PermissionModel
};
use App\Services\{
    AuthenticationService,
    JwtService,
    RefreshTokenService
};
use CodeIgniter\HTTP\ResponseInterface;

class AuthController extends BaseController
{
    private AuthenticationService $authenticationService;

    private const REFRESH_COOKIE = 'mediassist_refresh_token';

    private const REFRESH_COOKIE_PATH = '/api/v1/auth';

    public function __construct()
    {
        $this->authenticationService = new AuthenticationService(
            new UserModel(),
            new RoleModel(),
            new PermissionModel(),
            new JwtService(),
            new RefreshTokenService()
        );
    }

    /**
     * POST /api/v1/auth/login
     */
    public function login(): ResponseInterface
    {
        $payload = $this->request->getJSON(true);

        if (!is_array($payload)) {
            return $this->response
                ->setStatusCode(400)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid JSON request body.',
                ]);
        }

        $rules = [
            'email' => [
                'rules' => 'required|valid_email|max_length[255]',
                'errors' => [
                    'required' => 'Email address is required.',
                    'valid_email' => 'Please provide a valid email address.',
                ],
            ],
            'password' => [
                'rules' => 'required|string',
                'errors' => [
                    'required' => 'Password is required.',
                ],
            ],
        ];

        if (!$this->validateData($payload, $rules)) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $this->validator->getErrors(),
                ]);
        }

        $result = $this->authenticationService->authenticate(
            $payload['email'],
            $payload['password'],
            $this->requestContext()
        );

        if ($result === null) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid email or password.',
                ]);
        }

        // Extract refresh token for the HttpOnly cookie.
        $refreshToken = $result['refresh_token'];

        unset(
            $result['refresh_token'],
            $result['refresh_token_expires_at']
        );

        $this->setRefreshCookie($refreshToken);

        return $this->response
            ->setStatusCode(200)
            ->setJSON([
                'success' => true,
                'message' => 'Login successful.',
                'data' => $result,
            ]);
    }

    /**
     * POST /api/v1/auth/refresh
     */
    public function refresh(): ResponseInterface
    {
        $refreshToken = $this->request->getCookie(
            self::REFRESH_COOKIE
        );

        if (!is_string($refreshToken) || $refreshToken === '') {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Refresh token is missing.',
                ]);
        }

        $result = $this->authenticationService->refresh(
            $refreshToken,
            $this->requestContext()
        );

        if ($result === null) {
            $this->clearRefreshCookie();

            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid or expired refresh token.',
                ]);
        }

        // Extract the rotated refresh token.
        $newRefreshToken = $result['refresh_token'];

        unset(
            $result['refresh_token'],
            $result['refresh_token_expires_at']
        );

        // Send replacement refresh token.
        $this->setRefreshCookie($newRefreshToken);

        return $this->response
            ->setStatusCode(200)
            ->setJSON([
                'success' => true,
                'message' => 'Token refreshed successfully.',
                'data' => $result,
            ]);
    }

    /**
     * GET /api/v1/auth/me
     */
    public function me(): ResponseInterface
    {
        $user = $this->request->getServer('AUTHENTICATED_USER');

        if (!is_array($user)) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ]);
        }

        $userId = (int) $user['id'];

        $roleModel = new RoleModel();
        $permissionModel = new PermissionModel();

        $roles = $roleModel->getUserRoles($userId);
        $permissions = $permissionModel->getUserPermissions($userId);

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Authenticated user retrieved successfully.',
            'data' => [
                'user' => $user,
                'roles' => array_values(array_unique(
                    array_column($roles, 'slug')
                )),
                'permissions' => array_values(array_unique(
                    array_column($permissions, 'slug')
                )),
            ],
        ]);
    }

    /**
     * Get request metadata.
     */
    private function requestContext(): array
    {
        return [
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => $this->request
                ->getUserAgent()
                ->getAgentString(),
        ];
    }

    /**
     * Set refresh token as an HttpOnly cookie.
     */
    private function setRefreshCookie(string $token): void
    {
        $this->response->setCookie([
            'name' => self::REFRESH_COOKIE,
            'value' => $token,
            'expire' => (int) env('REFRESH_TOKEN_TTL', 604800),
            'path' => self::REFRESH_COOKIE_PATH,
            'secure' => ENVIRONMENT === 'production',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Clear refresh token cookie.
     */
    private function clearRefreshCookie(): void
    {
        $this->response->deleteCookie(
            self::REFRESH_COOKIE,
            '',
            self::REFRESH_COOKIE_PATH
        );
    }
}