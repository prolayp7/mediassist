<?php

namespace App\Filters;

use App\Models\{AccessTokenRevocationModel,UserModel};
use App\Services\JwtService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\{RequestInterface,ResponseInterface};

class AuthenticationFilter implements FilterInterface
{
    private JwtService $jwtService;

    private UserModel $userModel;

    private AccessTokenRevocationModel $revocationModel;

    public function __construct()
    {
        $this->jwtService = new JwtService();
        $this->userModel = new UserModel();
        $this->revocationModel = new AccessTokenRevocationModel();
    }

    public function before(
        RequestInterface $request,
        $arguments = null
    ) {
        $authorizationHeader = trim(
            $request->getHeaderLine('Authorization')
        );

        $token = null;

        // 1. Prefer an Authorization Bearer token.
        if (
            $authorizationHeader !== '' &&
            preg_match(
                '/^Bearer\s+(.+)$/i',
                $authorizationHeader,
                $matches
            )
        ) {
            $token = trim($matches[1]);
        } elseif ($authorizationHeader === '') {

            // 2. Fall back to the browser's HttpOnly access-token cookie.
            $cookieToken = $request->getCookie(
                'mediassist_access_token'
            );

            if (is_string($cookieToken) && $cookieToken !== '') {
                $token = $cookieToken;
            }
        }

        if (!is_string($token) || $token === '') {
            return $this->unauthorized();
        }

        // Validate normal MediAssist access token first.
        $claims = $this->jwtService->validateAccessToken($token);

        // If it is not a normal access token, try delegated MCP token.
        if ($claims === null) {
            $claims = $this->jwtService->validateMcpAccessToken($token);
        }

        // Reject tokens that fail both validation methods.
        if ($claims === null) {
            return $this->unauthorized();
        }

        $userId = $claims['sub'] ?? null;
        $jti = $claims['jti'] ?? null;
        

        if (! is_numeric($userId) || (int) $userId <= 0 || ! is_string($jti) || $jti === '') {
            return $this->unauthorized();
        }

        $userId = (int) $userId;

        // Reject revoked access tokens.
        if ($this->revocationModel->isRevoked($jti)) {
            return $this->unauthorized();
        }

        // Load the user and ensure the account is active.
        $user = $this->userModel->findPublicById($userId);

        if (
            $user === null ||
            ($user['status'] ?? null) !== 'active'
        ) {
            return $this->unauthorized();
        }

        // Validate user-level token version.
        $tokenVersion = $claims['ver'] ?? null;
        $userTokenVersion = $user['token_version'] ?? null;

        if (! is_numeric($tokenVersion) || ! is_numeric($userTokenVersion) || (int) $tokenVersion !== (int) $userTokenVersion) {
            return $this->unauthorized();
        }

        // Attach authenticated user context to the request.
        $server = $request->getServer();

        $server['AUTHENTICATED_USER'] = $user;
        $server['AUTHENTICATED_USER_ID'] = $userId;
        $server['AUTHENTICATED_TOKEN_JTI'] = $jti;
        $server['AUTHENTICATED_TOKEN_USE'] = $claims['token_use'] ?? null;

        $request->setGlobal('server', $server);

        return null;
    }

    public function after(RequestInterface $request,ResponseInterface $response,$arguments = null) {
        // No post-processing required.
    }

    private function unauthorized(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(401)
            ->setJSON([
                'success' => false,
                'message' => 'Unauthenticated.',
            ]);
    }
}