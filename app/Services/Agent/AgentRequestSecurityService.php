<?php

namespace App\Services\Agent;

use App\Exceptions\AuthorizationException;
use App\Services\AuthorizationService;
use CodeIgniter\HTTP\RequestInterface;
use InvalidArgumentException;

class AgentRequestSecurityService
{
    private AuthorizationService $authorizationService;

    public function __construct(
        ?AuthorizationService $authorizationService = null
    ) {
        $this->authorizationService = $authorizationService
            ?? new AuthorizationService();
    }

    /**
     * Return the user identity set by AuthenticationFilter and require RBAC.
     *
     * Request-body identity fields are deliberately never consulted.
     *
     * @throws AuthorizationException
     */
    public function requirePermission(
        RequestInterface $request,
        string $permission
    ): int {
        if (
            ! str_starts_with($permission, 'agent.')
            || preg_match(
                '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D',
                $permission
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'A valid agent permission is required.'
            );
        }

        $userId = $request->getServer('AUTHENTICATED_USER_ID');

        if (! is_int($userId) || $userId <= 0) {
            throw new AuthorizationException(
                'Authentication is required.'
            );
        }

        if (! $this->authorizationService->hasPermission($userId, $permission)) {
            throw new AuthorizationException(
                'You do not have permission to perform this action.'
            );
        }

        return $userId;
    }
}
