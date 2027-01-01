<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\{UserModel,RoleModel,PermissionModel};
use App\Services\{AuthenticationService,JwtService,RefreshTokenService,PasswordChangeService,PasswordResetService,AuditLogService};
use CodeIgniter\HTTP\ResponseInterface;

class AuthController extends BaseController
{
    private AuthenticationService $authenticationService;
    private const REFRESH_COOKIE = 'mediassist_refresh_token';
    private const REFRESH_COOKIE_PATH = '/api/v1/auth';
    private PasswordChangeService $passwordChangeService;
    private PasswordResetService $passwordResetService;
    private AuditLogService $auditLogService;

    public function __construct()
    {
        $this->authenticationService = new AuthenticationService(
            new UserModel(),
            new RoleModel(),
            new PermissionModel(),
            new JwtService(),
            new RefreshTokenService()
        );
        $this->passwordChangeService = new PasswordChangeService();
        $this->passwordResetService = new PasswordResetService();
        $this->auditLogService = new AuditLogService();
    }

    public function checkEmailAvailability(): ResponseInterface
    {
        $ipAddress = (string) $this->request->getIPAddress();

        if ($this->isRateLimited('email_availability:' . $ipAddress, 60, 900)) {
            return $this->rateLimitResponse();
        }

        $email = $this->request->getGet('email');

        if (! is_string($email)) {
            return $this->response->setJSON(false);
        }

        $email = strtolower(trim($email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setJSON(false);
        }

        $userModel = new UserModel();

        return $this->response->setJSON(
            ! $userModel->emailExistsIncludingDeleted($email)
        );
    }

    public function register()
    {
        $db = \Config\Database::connect();

        $firstName = trim((string) $this->request->getPost('first_name'));
        $lastName = trim((string) $this->request->getPost('last_name'));
        $email = strtolower(trim((string) $this->request->getPost('email')));
        $dateOfBirth = trim((string) $this->request->getPost('date_of_birth'));
        $gender = trim((string) $this->request->getPost('gender'));
        $address = trim((string) $this->request->getPost('address'));
        $password = (string) $this->request->getPost('password');
        $confirmPassword = (string) $this->request->getPost('confirm_password');

        // Validate required fields.
        $errors = [];

        if ($firstName === '' || mb_strlen($firstName) > 100) {
            $errors['first_name'] = 'First name is required and must not exceed 100 characters.';
        }

        if ($lastName === '' || mb_strlen($lastName) > 100) {
            $errors['last_name'] = 'Last name is required and must not exceed 100 characters.';
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        if (! in_array($gender, ['male', 'female', 'other'], true)) {
            $errors['gender'] = 'Please select a valid gender.';
        }

        if ($address === '') {
            $errors['address'] = 'Address is required.';
        }

        $passwordHasStrength =
            preg_match('/[a-z]/', $password) === 1 &&
            preg_match('/[A-Z]/', $password) === 1 &&
            preg_match('/\d/', $password) === 1 &&
            preg_match('/[^A-Za-z0-9\s]/', $password) === 1;

        if (
            strlen($password) < 12 ||
            strlen($password) > 72 ||
            ! $passwordHasStrength
        ) {
            $errors['password'] = 'Password must be 12-72 bytes and include an uppercase letter, a lowercase letter, a number, and a symbol.';
        }

        if ($password !== $confirmPassword) {
            $errors['confirm_password'] = 'Passwords do not match.';
        }

        // Validate date of birth and minimum age.
        $dob = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);

        if (
            ! $dob ||
            $dob->format('Y-m-d') !== $dateOfBirth ||
            $dob > new \DateTimeImmutable('today') ||
            $dob->diff(new \DateTimeImmutable('today'))->y < 18
        ) {
            $errors['date_of_birth'] = 'You must be at least 18 years old to register.';
        }

        if ($errors !== []) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => 'Please correct the highlighted fields.',
                    'errors'  => $errors,
                ]);
        }

        // Check for an existing account.
        $userModel = new \App\Models\UserModel($db);

        if ($userModel->emailExistsIncludingDeleted($email)) {
            return $this->response
                ->setStatusCode(409)
                ->setJSON([
                    'success' => false,
                    'message' => 'An account with this email address already exists.',
                    'errors'  => [
                        'email' => 'This email address is already registered.',
                    ],
                ]);
        }

        // Validate optional profile picture.
        $profilePicture = $this->request->getFile('profile_picture');
        $profilePicturePath = null;
        $uploadedFilePath = null;

        if ($profilePicture && $profilePicture->getError() !== UPLOAD_ERR_NO_FILE) {
            if (! $profilePicture->isValid()) {
                return $this->response
                    ->setStatusCode(422)
                    ->setJSON([
                        'success' => false,
                        'message' => 'The profile picture upload is invalid.',
                    ]);
            }

            if ($profilePicture->getSizeByUnit('kb') > 2048) {
                return $this->response
                    ->setStatusCode(422)
                    ->setJSON([
                        'success' => false,
                        'message' => 'Profile picture must not exceed 2 MB.',
                    ]);
            }

            $allowedMimeTypes = [
                'image/jpeg',
                'image/png',
                'image/webp',
            ];

            $mimeType = $profilePicture->getMimeType();

            if (! in_array($mimeType, $allowedMimeTypes, true)) {
                return $this->response
                    ->setStatusCode(422)
                    ->setJSON([
                        'success' => false,
                        'message' => 'Only JPG, PNG and WEBP images are allowed.',
                    ]);
            }

            // Verify that the uploaded file is actually an image.
            $imageInfo = getimagesize($profilePicture->getTempName());

            if (
                $imageInfo === false ||
                ! in_array($imageInfo['mime'], $allowedMimeTypes, true)
            ) {
                return $this->response
                    ->setStatusCode(422)
                    ->setJSON([
                        'success' => false,
                        'message' => 'The uploaded file is not a valid image.',
                    ]);
            }
        }

        $uploadDirectory = WRITEPATH . 'uploads/patient-profiles';

        if (! is_dir($uploadDirectory) &&
            ! mkdir($uploadDirectory, 0750, true) &&
            ! is_dir($uploadDirectory)
        ) {
            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to prepare profile picture storage.',
                ]);
        }

        // Start one transaction for all database records.
        $db->transBegin();

        try {
            $roleModel = new \App\Models\RoleModel($db);
            $patientProfileModel = new \App\Models\PatientProfileModel($db);

            $patientRole = $roleModel->findBySlug('patient');

            if (! $patientRole) {
                throw new \RuntimeException('Patient role is not configured.');
            }

            // Move the validated image into private application storage.
            if ($profilePicture && $profilePicture->isValid()) {
                $newFileName = $profilePicture->getRandomName();

                $profilePicture->move($uploadDirectory, $newFileName);

                $uploadedFilePath = $uploadDirectory . DIRECTORY_SEPARATOR . $newFileName;
                $profilePicturePath = 'uploads/patient-profiles/' . $newFileName;
            }

            // Create user account.
            $userId = $userModel->insert([
                'name'              => $firstName . ' ' . $lastName,
                'email'             => $email,
                'password_hash'     => password_hash($password, PASSWORD_DEFAULT),
                'token_version'     => 0,
                'phone'             => null,
                'status'            => 'active',
                'email_verified_at' => null,
            ], true);

            if (! $userId) {
                throw new \RuntimeException('Unable to create user account.');
            }

            // Create patient profile.
            $profileId = $patientProfileModel->insert([
                'user_id'         => $userId,
                'date_of_birth'   => $dateOfBirth,
                'gender'          => $gender,
                'address'         => $address,
                'profile_picture' => $profilePicturePath,
            ], true);

            if (! $profileId) {
                throw new \RuntimeException('Unable to create patient profile.');
            }

            // Assign the patient role.
            $roleAssigned = $db->table('user_roles')->insert([
                'user_id'    => $userId,
                'role_id'    => $patientRole['id'],
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            if (! $roleAssigned) {
                throw new \RuntimeException('Unable to assign patient role.');
            }

            if ($db->transStatus() === false || ! $db->transCommit()) {
                throw new \RuntimeException('Registration transaction failed.');
            }

            return $this->response
                ->setStatusCode(201)
                ->setJSON([
                    'success' => true,
                    'message' => 'Your patient account has been created successfully. You can now sign in.',
                    'data'    => [
                        'user_id' => $userId,
                        'name'    => $firstName . ' ' . $lastName,
                        'email'   => $email,
                        'role'    => 'patient',
                    ],
                ]);

        } catch (\Throwable $exception) {
            $db->transRollback();

            // Remove the uploaded image if database registration failed.
            if ($uploadedFilePath && is_file($uploadedFilePath)) {
                unlink($uploadedFilePath);
            }

            log_message('error', 'Patient registration failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to complete registration. Please try again.',
                ]);
        }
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
        $ipAddress = (string) $this->request->getIPAddress();
        $rateLimitKeys = $this->getLoginRateLimitKeys(
            $payload['email'],
            $ipAddress
        );
        // IP-based limit.
        $ipLimit = (int) env('LOGIN_IP_LIMIT', 20);
        $ipWindow = (int) env('LOGIN_IP_WINDOW', 900);
        if ($this->isRateLimited(
            $rateLimitKeys['ip'],
            $ipLimit,
            $ipWindow
        )) {
            return $this->rateLimitResponse();
        }
        // IP + email-based limit.
        $emailIpLimit = (int) env('LOGIN_EMAIL_IP_LIMIT', 5);
        $emailIpWindow = (int) env('LOGIN_EMAIL_IP_WINDOW', 900);
        if ($this->isRateLimited(
            $rateLimitKeys['email_ip'],
            $emailIpLimit,
            $emailIpWindow
        )) {
            return $this->rateLimitResponse();
        }
        $normalizedEmail = strtolower(trim($payload['email']));
        $result = $this->authenticationService->authenticate(
            $normalizedEmail,
            $payload['password'],
            $this->requestContext()
        );
        if ($result === null) {
            $delayMs = $this->registerFailedLogin(
                $normalizedEmail,
                $ipAddress
            );
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid email or password.',
                ]);
        }
        // Authentication succeeded: reset progressive-delay counter.
        $this->clearFailedLoginCounter(
            $normalizedEmail,
            $ipAddress
        );
        // Record successful login.
        $this->recordSuccessfulLogin(
            (int) $result['user']['id'],
            $normalizedEmail,
            $ipAddress
        );
        // Determine whether this is a browser-cookie authentication request.
        $cookieAuthentication = (
            $this->request->getHeaderLine('X-Auth-Mode') === 'cookie'
        );
        // Extract tokens before removing sensitive fields from the response.
        $refreshToken = $result['refresh_token'];
        $accessToken = $result['access_token'];
        $this->setRefreshCookie($refreshToken);
        if ($cookieAuthentication) {
            $this->setAccessCookie(
                $accessToken,
                (int) $result['access_token_expires_in']
            );
            // Do not expose the access token to browser JavaScript.
            unset($result['access_token']);
        }
        unset(
            $result['refresh_token'],
            $result['refresh_token_expires_at']
        );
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
        $authorizationHeader = trim(
            $this->request->getHeaderLine('Authorization')
        );
        $accessToken = null;
        // 1. Prefer Authorization Bearer token.
        if (
            $authorizationHeader !== '' &&
            preg_match(
                '/^Bearer\s+(.+)$/i',
                $authorizationHeader,
                $matches
            )
        ) {
            $accessToken = trim($matches[1]);
        } elseif ($authorizationHeader === '') {
            // 2. Fall back to the browser's HttpOnly access-token cookie.
            $cookieToken = $this->request->getCookie(
                'mediassist_access_token'
            );
            if (is_string($cookieToken) && $cookieToken !== '') {
                $accessToken = $cookieToken;
            }
        }
        // No access token available.
        if (!is_string($accessToken) || $accessToken === '') {
            $this->clearAccessCookie();
            $this->clearRefreshTokenCookie();
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ]);
        }
        // Read the refresh token from its HttpOnly cookie.
        $refreshToken = $this->request->getCookie(
            self::REFRESH_COOKIE
        );
        try {
            // Revoke the access token and refresh-token session.
            $this->authenticationService->logout(
                $accessToken,
                is_string($refreshToken) ? $refreshToken : null
            );
            // Record logout activity.
            $this->auditLogService->record(
                (int) $this->request->getServer('AUTHENTICATED_USER_ID'),
                'auth.logout',
                'user',
                (string) $this->request->getServer('AUTHENTICATED_USER_ID')
            );
            $this->clearAccessCookie();
            $this->clearRefreshTokenCookie();
            return $this->response->setJSON([
                'success' => true,
                'message' => 'Logout successful.',
            ]);
        } catch (\Throwable $exception) {
            log_message(
                'error',
                'Logout failed: {message}',
                ['message' => $exception->getMessage()]
            );
            $this->clearAccessCookie();
            $this->clearRefreshTokenCookie();
            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to complete logout.',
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
        $cookieAuthentication = (
            $this->request->getHeaderLine('X-Auth-Mode') === 'cookie'
        );
        if ($cookieAuthentication) {
            $this->setAccessCookie(
                $result['access_token'],
                (int) $result['access_token_expires_in']
            );
        }
        unset(
            $result['refresh_token'],
            $result['refresh_token_expires_at']
        );
        if ($cookieAuthentication) {
            unset($result['access_token']);
        }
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
     * POST /api/v1/auth/mcp-token
     *
     * Exchange an authenticated MediAssist API token
     * for a short-lived MCP access token.
     */
    public function issueMcpToken(): ResponseInterface
    {
        // Require an explicit Bearer token.
        // Do not allow browser-cookie authentication here.
        $authorizationHeader = trim(
            $this->request->getHeaderLine('Authorization')
        );

        if (
            $authorizationHeader === '' ||
            ! preg_match(
                '/^Bearer\s+(.+)$/i',
                $authorizationHeader,
                $matches
            )
        ) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'A valid Bearer token is required.',
                ]);
        }

        // The AuthenticationFilter has already validated this token.
        $user = $this->request->getServer('AUTHENTICATED_USER');

        $userId = (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );

        if (! is_array($user) || $userId <= 0) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ]);
        }

        // Limit MCP token issuance per authenticated user.
        if ($this->isRateLimited(
            'mcp_token:' . $userId,
            10,
            60
        )) {
            return $this->rateLimitResponse();
        }

        try {
            $jwtService = new JwtService();

            $tokenVersion = (int) ($user['token_version'] ?? 0);

            $tokenData = $jwtService->generateMcpAccessToken(
                $userId,
                $tokenVersion
            );

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'message' => 'MCP access token generated successfully.',
                    'data' => $tokenData,
                ]);

        } catch (\Throwable $exception) {

            log_message(
                'error',
                'MCP token generation failed: {message}',
                [
                    'message' => $exception->getMessage(),
                ]
            );

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to generate MCP access token.',
                ]);
        }
    }


    /**
     * POST /api/v1/auth/mcp-introspect
     *
     * Validate an MCP access token for the MCP server.
     *
     * Authentication:
     * X-MCP-Service-Key: <shared service secret>
     *
     * Request:
     * {
     *     "token": "<MCP access token>"
     * }
     */
    public function mcpIntrospect(): ResponseInterface
    {
        // 1. Authenticate the calling MCP service.
        $configuredSecret = (string) env(
            'MCP_INTROSPECTION_SECRET',
            ''
        );

        $providedSecret = $this->request->getHeaderLine(
            'X-MCP-Service-Key'
        );

        // Fail closed if the service secret is not configured.MCP_INTROSPECTION_SECRET should be a strong random secret. A 64-character hexadecimal value generated using openssl rand -hex 32 is suitable.
        if (strlen($configuredSecret) < 32) {
            log_message(
                'critical',
                'MCP introspection secret is not configured.'
            );

            return $this->response
                ->setStatusCode(503)
                ->setJSON([
                    'success' => false,
                    'message' => 'MCP introspection is unavailable.',
                ]);
        }

        if (
            $providedSecret === '' ||
            ! hash_equals($configuredSecret, $providedSecret)
        ) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unauthorised service.',
                ]);
        }

        // 2. Apply rate limiting after service authentication.
        $ipAddress = (string) $this->request->getIPAddress();

        if (
            $this->isRateLimited(
                'mcp_introspect:' . $ipAddress,
                120,
                60
            )
        ) {
            return $this->rateLimitResponse();
        }

        // 3. Read the token from the JSON request body.
        $payload = $this->request->getJSON(true);

        if (
            ! is_array($payload) ||
            ! isset($payload['token']) ||
            ! is_string($payload['token']) ||
            trim($payload['token']) === '' ||
            strlen($payload['token']) > 8192
        ) {
            return $this->response
                ->setStatusCode(400)
                ->setJSON([
                    'success' => false,
                    'message' => 'A valid token field is required.',
                ]);
        }

        $token = trim($payload['token']);

        try {
            // 4. Validate MCP JWT signature and claims.
            $jwtService = new JwtService();

            $claims = $jwtService->validateMcpAccessToken($token);

            if ($claims === null) {
                return $this->response->setJSON([
                    'active' => false,
                ]);
            }

            $userId = (int) ($claims['sub'] ?? 0);
            $jti = $claims['jti'] ?? null;
            $tokenVersion = $claims['ver'] ?? null;

            if (
                $userId <= 0 ||
                ! is_string($jti) ||
                $jti === '' ||
                ! is_numeric($tokenVersion)
            ) {
                return $this->response->setJSON([
                    'active' => false,
                ]);
            }

            // 5. Check database-backed token revocation.
            $revocationModel = new \App\Models\AccessTokenRevocationModel();

            if ($revocationModel->isRevoked($jti)) {
                return $this->response->setJSON([
                    'active' => false,
                ]);
            }

            // 6. Check that the user still exists and is active.
            $userModel = new UserModel();

            $user = $userModel->findPublicById($userId);

            if (
                $user === null ||
                ($user['status'] ?? null) !== 'active' ||
                ! is_numeric($user['token_version'] ?? null) ||
                (int) $user['token_version'] !== (int) $tokenVersion
            ) {
                return $this->response->setJSON([
                    'active' => false,
                ]);
            }

            // 7. Return only the minimum claims required by MCP.
            return $this->response->setJSON([
                'active' => true,
                'sub' => (string) $userId,
                'scope' => $claims['scope'],
                'exp' => $claims['exp'],
            ]);

        } catch (\Throwable $exception) {

            log_message(
                'error',
                'MCP token introspection failed: {message}',
                [
                    'message' => $exception->getMessage(),
                ]
            );

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unable to validate MCP access token.',
                ]);
        }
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
     * POST /api/v1/auth/change-password
     */
    public function changePassword(): ResponseInterface
    {
        $payload = $this->request->getJSON(true);
        if (! is_array($payload)) {
            return $this->response
                ->setStatusCode(400)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid request body.',
                ]);
        }
        $rules = [
            'current_password' => 'required|string',
            'new_password' => 'required|string|min_length[12]',
            'new_password_confirmation' => 'required|string',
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
        $currentPassword = $payload['current_password'];
        $newPassword = $payload['new_password'];
        $confirmation = $payload['new_password_confirmation'];
        if ($newPassword !== $confirmation) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => 'Password confirmation does not match.',
                ]);
        }
        if (mb_strlen($newPassword) < 12) {
            return $this->response
                ->setStatusCode(422)
                ->setJSON([
                    'success' => false,
                    'message' => 'New password must contain at least 12 characters.',
                ]);
        }
        $userId = (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );
        if ($userId <= 0) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ]);
        }
        $result = $this->passwordChangeService->changePassword(
            $userId,
            $currentPassword,
            $newPassword,
            $this->requestContext()
        );
        if (! $result['success']) {
            $reason = $result['reason'] ?? 'operation_failed';
            $responses = [
                'invalid_current_password' => [
                    400,
                    'Current password is incorrect.',
                ],
                'same_password' => [
                    422,
                    'New password must be different from the current password.',
                ],
                'password_too_short' => [
                    422,
                    'New password must contain at least 12 characters.',
                ],
                'invalid_user' => [
                    401,
                    'Unauthenticated.',
                ],
            ];
            [$statusCode, $message] = $responses[$reason] ?? [
                500,
                'Unable to change password. Please try again.',
            ];
            return $this->response
                ->setStatusCode($statusCode)
                ->setJSON([
                    'success' => false,
                    'message' => $message,
                ]);
        }
        // Invalidate the browser's refresh-token cookie.
        $this->clearRefreshCookie();
        return $this->response
            ->setStatusCode(200)
            ->setJSON([
                'success' => true,
                'message' => 'Password changed successfully. Please log in again.',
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
            'secure' => config(\Config\Cookie::class)->secure
                || $this->request->isSecure(),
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

    /**
     * Generate a cache-safe key for all application cache operations.
     *
     * CodeIgniter's cache handlers reserve characters such as:
     * {}()/\\@:
     */
    private function getSafeCacheKey(string $identifier): string
    {
        return 'mediassist_' . hash('sha256', $identifier);
    }

    private function isRateLimited(
        string $key,
        int $limit,
        int $window
    ): bool {
        $throttler = service('throttler');
        // Convert arbitrary identifiers into cache-safe keys.
        $safeKey = $this->getSafeCacheKey($key);
        return $throttler->check(
            $safeKey,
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

    public function csrf()
    {
        $origin = rtrim(
            trim($this->request->getHeaderLine('Origin')),
            '/'
        );
        $allowedOrigins = array_filter(
            array_map(
                static fn ($value) => rtrim(trim($value), '/'),
                explode(
                    ',',
                    (string) env('MEDIASSIST_ALLOWED_ORIGINS', '')
                )
            )
        );
        if (
            $origin === '' ||
            ! in_array($origin, $allowedOrigins, true)
        ) {
            return $this->response
                ->setStatusCode(403)
                ->setJSON([
                    'success' => false,
                    'message' => 'Origin not allowed.',
                ]);
        }
        $csrfService = new \App\Services\CsrfService();
        $token = $csrfService->generateToken();
        $this->response->setCookie(
            'mediassist_csrf_token',
            $token,
            3600,
            '',
            '/api/v1',
            '',
            $this->request->isSecure(),
            false,
            'Lax'
        );
        return $this->response
            ->setJSON([
                'success' => true,
                'csrf_token' => $token,
            ]);
    }

    private function getLoginRateLimitKeys(string $email, string $ipAddress): array
    {
        $normalizedEmail = strtolower(trim($email));
        return [
            'ip' => 'mediassist:login:ip:'
                . hash('sha256', $ipAddress),
            'email_ip' => 'mediassist:login:email-ip:'
                . hash('sha256', $ipAddress . '|' . $normalizedEmail),
        ];
    }

    /**
     * Record a failed login and return the progressive delay in milliseconds.
     */
    private function registerFailedLogin(
        string $email,
        string $ipAddress
    ): int {
        $normalizedEmail = strtolower(trim($email));
        $key = $this->getSafeCacheKey(
            'login_failures:' . $ipAddress . '|' . $normalizedEmail
        );
        $cache = service('cache');
        $failures = (int) ($cache->get($key) ?? 0);
        $failures++;
        $ttl = max(
            60,
            (int) env('LOGIN_FAILURE_COUNTER_TTL', 900)
        );
        $cache->save($key, $failures, $ttl);
        $baseDelay = max(
            0,
            (int) env('LOGIN_FAILURE_DELAY_MS', 300)
        );
        $maximumDelay = max(
            0,
            (int) env('LOGIN_MAX_FAILURE_DELAY_MS', 2000)
        );
        // Exponential backoff, capped to avoid excessive request delays.
        $delay = $baseDelay;
        for ($i = 1; $i < $failures && $delay < $maximumDelay; $i++) {
            $delay = min($delay * 2, $maximumDelay);
        }
        $delay = min($delay, $maximumDelay);
        // Audit failures without recording credentials or raw email.
        try {
            $this->auditLogService->record(
                ull,
                'auth.login_failed',
                'authentication',
                ull,
                [],
                [],
                [
                    'email_hash' => hash('sha256', $normalizedEmail),
                    'failure_count' => $failures,
                    'failure_reason' => 'invalid_credentials',
                    'progressive_delay_ms' => $delay,
                ],
                $ipAddress,
                substr(
                    $this->request->getUserAgent()->getAgentString(),
                    0,
                    512
                )
            );
        } catch (\Throwable $exception) {
            log_message('error', 'Failed-login audit recording failed: {message}', [
                'message' => $exception->getMessage(),
            ]);
        }
        return $delay;
    }
    /**
     * Clear the progressive-delay counter after successful authentication.
     */
    private function clearFailedLoginCounter(
        string $email,
        string $ipAddress
    ): void {
        $normalizedEmail = strtolower(trim($email));
        $key = $this->getSafeCacheKey(
            'login_failures:' . $ipAddress . '|' . $normalizedEmail
        );
        service('cache')->delete($key);
    }
    /**
     * Record successful authentication.
     */
    private function recordSuccessfulLogin(
        int $userId,
        string $email,
        string $ipAddress
    ): void {
        try {
            $this->auditLogService->record(
                $userId,
                'auth.login_succeeded',
                'authentication',
                $userId,
                [],
                [],
                [
                    'email_hash' => hash(
                        'sha256',
                        strtolower(trim($email))
                    ),
                ],
                $ipAddress,
                substr(
                    $this->request->getUserAgent()->getAgentString(),
                    0,
                    512
                )
            );
        } catch (\Throwable $exception) {
            log_message('error', 'Successful-login audit recording failed: {message}', [
                'message' => $exception->getMessage(),
            ]);
        }
    }
    /**
     * Set the access token as an HttpOnly cookie.
     */
    private function setAccessCookie(
        string $token,
        int $expiresIn
    ): void {
        $this->response->setCookie([
            'name' => 'mediassist_access_token',
            'value' => $token,
            'expire' => max(1, $expiresIn),
            'path' => '/',
            'secure' => config(\Config\Cookie::class)->secure
                || $this->request->isSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    /**
     * Clear the browser access-token cookie.
     */
    private function clearAccessCookie(): void
    {
        $this->response->deleteCookie(
            'mediassist_access_token',
            '',
            '/'
        );
    }
    public function sessionStatus()
    {
        $accessToken = $this->request->getCookie('mediassist_access_token');
        // No access cookie means the visitor is not authenticated.
        if (!is_string($accessToken) || $accessToken === '') {
            return $this->response->setJSON([
                'success' => true,
                'authenticated' => false,
            ]);
        }
        $jwtService = new \App\Services\JwtService();
        $claims = $jwtService->validateAccessToken($accessToken);
        if ($claims === null) {
            return $this->response->setJSON([
                'success' => true,
                'authenticated' => false,
            ]);
        }
        $userId = $claims['sub'] ?? null;
        $jti = $claims['jti'] ?? null;
        $tokenVersion = $claims['ver'] ?? null;
        if (
            !is_numeric($userId)
            || (int) $userId <= 0
            || !is_string($jti)
            || $jti === ''
        ) {
            return $this->response->setJSON([
                'success' => true,
                'authenticated' => false,
            ]);
        }
        $revocationModel = new \App\Models\AccessTokenRevocationModel();
        if ($revocationModel->isRevoked($jti)) {
            return $this->response->setJSON([
                'success' => true,
                'authenticated' => false,
            ]);
        }
        $userModel = new \App\Models\UserModel();
        $user = $userModel->findPublicById((int) $userId);
        if (
            $user === null
            || ($user['status'] ?? null) !== 'active'
            || !is_numeric($tokenVersion)
            || !is_numeric($user['token_version'] ?? null)
            || (int) $tokenVersion !== (int) $user['token_version']
        ) {
            return $this->response->setJSON([
                'success' => true,
                'authenticated' => false,
            ]);
        }
        return $this->response->setJSON([
            'success' => true,
            'authenticated' => true,
            'data' => [
                'user' => $user,
            ],
        ]);
    }
}
