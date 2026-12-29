<?php

namespace App\Filters;

use App\Services\AuthorizationService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AuthorizationFilter implements FilterInterface
{
    private AuthorizationService $authorizationService;

    public function __construct(
        ?AuthorizationService $authorizationService = null
    ) {
        $this->authorizationService = $authorizationService
            ?? new AuthorizationService();
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        // AuthenticationFilter must run before this filter.
        $userId = (int) $request->getServer('AUTHENTICATED_USER_ID');

        if ($userId <= 0) {
            return $this->unauthorized();
        }

        // No permission argument means access is not explicitly restricted.
        // Fail closed instead: require a permission on protected routes.
        if (empty($arguments)) {
            return $this->forbidden(
                'No permission requirement was configured for this route.'
            );
        }

        $requiredPermission = $arguments[0];

        if (!$this->authorizationService->hasPermission(
            $userId,
            $requiredPermission
        )) {
            return $this->forbidden(
                'You do not have permission to perform this action.'
            );
        }

        return null;
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        $arguments = null
    ) {
        // No post-processing required.
    }

    private function unauthorized(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(401)
            ->setJSON([
                'success' => false,
                'message' => 'Authentication is required.',
            ]);
    }

    private function forbidden(string $message): ResponseInterface
    {
        return service('response')
            ->setStatusCode(403)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}