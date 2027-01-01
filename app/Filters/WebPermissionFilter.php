<?php

namespace App\Filters;

use App\Services\AuthorizationService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\{RequestInterface,ResponseInterface};

class WebPermissionFilter implements FilterInterface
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
        $userId = (int) $request->getServer('AUTHENTICATED_USER_ID');
        $requiredPermission = $arguments[0] ?? null;

        if (
            $userId <= 0 ||
            ! is_string($requiredPermission) ||
            $requiredPermission === '' ||
            ! $this->authorizationService->hasPermission(
                $userId,
                $requiredPermission
            )
        ) {
            return service('response')
                ->setStatusCode(403)
                ->setBody(view('errors/html/error_403'));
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
}
