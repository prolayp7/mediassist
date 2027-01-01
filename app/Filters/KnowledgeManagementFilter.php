<?php

namespace App\Filters;

use App\Exceptions\AuthorizationException;
use App\Services\AuthorizationService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class KnowledgeManagementFilter implements FilterInterface
{
    private AuthorizationService $authorizationService;

    public function __construct(?AuthorizationService $authorizationService = null)
    {
        $this->authorizationService = $authorizationService
            ?? new AuthorizationService();
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        $tokenUse = $request->getServer('AUTHENTICATED_TOKEN_USE');
        if ($tokenUse !== 'access') {
            return $this->forbidden(
                'This operation requires a MediAssist access token.'
            );
        }

        $userId = (int) $request->getServer('AUTHENTICATED_USER_ID');

        try {
            $this->authorizationService->requireSuperAdmin($userId);
        } catch (AuthorizationException) {
            return $this->forbidden();
        }

        if (! $this->authorizationService->hasPermission(
            $userId,
            'knowledge.manage'
        )) {
            return $this->forbidden();
        }

        return null;
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        $arguments = null
    ) {
    }

    private function forbidden(
        string $message = 'You do not have permission to perform this action.'
    ): ResponseInterface {
        return service('response')
            ->setStatusCode(403)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}
