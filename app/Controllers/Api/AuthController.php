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
     * POST /api/v1/auth/logout
     */
    public function logout()
    {
        $authorizationHeader = $this->request->getHeaderLine('Authorization');

        // Extract Bearer token.
        if (!preg_match('/^Bearer\s+(.+)$/i', trim($authorizationHeader), $matches)) {
            $this->clearRefreshTokenCookie();

            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ]);
        }

        $accessToken = trim($matches[1]);

        // Read refresh token from HttpOnly cookie.
        $refreshToken = $this->request->getCookie('mediassist_refresh_token');

        try {
            $loggedOut = $this->authenticationService->logout(
                $accessToken,
                is_string($refreshToken) ? $refreshToken : null
            );

            $this->clearRefreshTokenCookie();

            if (!$loggedOut) {
                return $this->response
                    ->setStatusCode(401)
                    ->setJSON([
                        'success' => false,
                        'message' => 'Unable to authenticate the request.',
                    ]);
            }

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'message' => 'Logged out successfully.',
                ]);

        } catch (\Throwable $exception) {
            log_message('error', 'Logout failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            $this->clearRefreshTokenCookie();

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'An error occurred while logging out.',
                ]);
        }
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


    public function forgotPassword()
    {
        $payload = $this->request->getJSON(true);

        if (! is_array($payload)) {
            return $this->response
                ->setStatusCode(400)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid request payload.',
                ]);
        }

        $rules = [
            'email' => 'required|valid_email|max_length[255]',
        ];

        if (! $this->validateData($payload, $rules)) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $this->validator->getErrors(),
                ]);
        }

        try {
            $email = strtolower(trim($payload['email']));

            $ipAddress = (string) $this->request->getIPAddress();

            // Limit requests by client IP.
            $ipLimit = (int) env('PASSWORD_RESET_IP_LIMIT', 10);
            $ipWindow = (int) env('PASSWORD_RESET_IP_WINDOW', 3600);

            $ipKey = 'mediassist:forgot-password:ip:'
                . hash('sha256', $ipAddress);

            if ($this->isRateLimited($ipKey, $ipLimit, $ipWindow)) {
                return $this->rateLimitResponse();
            }

            // Limit requests by email address.
            $emailLimit = (int) env('PASSWORD_RESET_EMAIL_LIMIT', 3);
            $emailWindow = (int) env('PASSWORD_RESET_EMAIL_WINDOW', 3600);

            $emailKey = 'mediassist:forgot-password:email:'
                . hash('sha256', $email);

            if ($this->isRateLimited($emailKey, $emailLimit, $emailWindow)) {
                return $this->rateLimitResponse();
            }
            $result = $this->passwordResetService->issue($email);

            if ($result !== null) {
                $this->sendPasswordResetEmail(
                    $payload['email'],
                    $result['token']
                );
            }

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'message' => 'If the account exists, password reset instructions will be sent.',
                ]);

        } catch (\Throwable $exception) {
            log_message('error', 'Password reset request failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to process the password reset request.',
                ]);
        }
    }


    public function resetPassword()
    {
        $payload = $this->request->getJSON(true);

        if (! is_array($payload)) {
            return $this->response
                ->setStatusCode(400)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid request payload.',
                ]);
        }

        $rules = [
            'token' => 'required|string|max_length[128]',
            'new_password' => 'required|string|min_length[12]',
        ];

        if (! $this->validateData($payload, $rules)) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $this->validator->getErrors(),
                ]);
        }

        try {
            $ipAddress = (string) $this->request->getIPAddress();

            $ipLimit = 20;
            $ipWindow = 900;

            $ipKey = 'mediassist:reset-password:ip:'
                . hash('sha256', $ipAddress);

            if ($this->isRateLimited($ipKey, $ipLimit, $ipWindow)) {
                return $this->rateLimitResponse();
            }

            // Limit attempts against a particular reset token.
            $tokenLimit = (int) env('PASSWORD_RESET_TOKEN_LIMIT', 5);
            $tokenWindow = (int) env('PASSWORD_RESET_TOKEN_WINDOW', 900);

            $tokenKey = 'mediassist:reset-password:token:'
                . hash('sha256', $payload['token']);

            if ($this->isRateLimited($tokenKey, $tokenLimit, $tokenWindow)) {
                return $this->rateLimitResponse();
            }

            $reset = $this->passwordResetService->resetPassword(
                $payload['token'],
                $payload['new_password']
            );

            if (! $reset) {
                return $this->response
                    ->setStatusCode(400)
                    ->setJSON([
                        'success' => false,
                        'message' => 'The password reset link is invalid or has expired.',
                    ]);
            }

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'message' => 'Your password has been reset successfully. Please log in again.',
                ]);

        } catch (\InvalidArgumentException $exception) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => $exception->getMessage(),
                ]);

        } catch (\Throwable $exception) {
            log_message('error', 'Password reset failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to reset password.',
                ]);
        }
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

    private function clearRefreshTokenCookie(): void
    {
        $this->response->deleteCookie(
            'mediassist_refresh_token',
            '',
            '/api/v1/auth'
        );
    }

    private function sendPasswordResetEmail(
        string $email,
        string $rawToken
    ): void {
        $frontendUrl = rtrim(
            (string) env('MEDIASSIST_FRONTEND_URL', ''),
            '/'
        );

        if ($frontendUrl === '') {
            throw new \RuntimeException(
                'Frontend URL is not configured.'
            );
        }

        $resetUrl = $frontendUrl
            . '/reset-password?token='
            . urlencode($rawToken);

        $emailService = service('email');

        $emailService->setTo($email);
        $emailService->setSubject('MediAssist Password Reset');

        $emailService->setMessage(
            "Hello,\n\n"
            . "We received a request to reset your MediAssist password.\n\n"
            . "Use the following link to reset your password:\n"
            . $resetUrl
            . "\n\nThis link expires in 30 minutes and can only be used once.\n\n"
            . "If you did not request this reset, you can ignore this email."
        );

        if (! $emailService->send()) {
            log_message(
                'error',
                'Unable to deliver password reset email.'
            );

            throw new \RuntimeException(
                'Password reset email delivery failed.'
            );
        }
    }


    private function isRateLimited(
        string $key,
        int $limit,
        int $window
    ): bool {
        $throttler = service('throttler');

        return $throttler->check(
            $key,
            $limit,
            $window
        ) === false;
    }

    private function rateLimitResponse()
    {
        return $this->response
            ->setStatusCode(429)
            ->setJSON([
                'success' => false,
                'message' => 'Too many requests. Please try again later.',
            ]);
    }
}