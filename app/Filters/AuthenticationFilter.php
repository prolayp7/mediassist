<?php

namespace App\Filters;

use App\Models\UserModel;
use App\Services\JwtService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AuthenticationFilter implements FilterInterface
{
    private JwtService $jwtService;
    private UserModel $userModel;

    public function __construct(?JwtService $jwtService = null,?UserModel $userModel = null
    ) {
        $this->jwtService = $jwtService ?? new JwtService();
        $this->userModel = $userModel ?? new UserModel();
    }

    public function before(
        RequestInterface $request,
        $arguments = null
    ) {
        $authorizationHeader = $request->getHeaderLine('Authorization');

        if (
            !preg_match(
                '/^Bearer\s+([^\s]+)$/i',
                trim($authorizationHeader),
                $matches
            )
        ) {
            return $this->unauthorized('Authentication token is required.');
        }

        $token = $matches[1];

        // Validate JWT signature, expiry, issuer and audience.
        $claims = $this->jwtService->validateAccessToken($token);

        if ($claims === null) {
            return $this->unauthorized('Invalid or expired access token.');
        }

        $userId = (int) $claims['sub'];

        // Always check the current account status.
        $user = $this->userModel->findPublicById($userId);

        if ($user === null || $user['status'] !== 'active') {
            return $this->unauthorized('User account is inactive or unavailable.');
        }

        /*
         * Store authenticated identity in request server data.
         * Controllers can retrieve it using getServer().
         */
        $request->setGlobal('server', [
            'AUTHENTICATED_USER' => $user,
            'AUTHENTICATED_USER_ID' => $userId,
        ]);

        return null;
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        $arguments = null
    ) {
        // No post-processing required.
    }

    private function unauthorized(string $message): ResponseInterface
    {
        return service('response')
            ->setStatusCode(401)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}