<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\AuthorizationService;
use App\Services\UserManagementService;
use InvalidArgumentException;
use Throwable;
use App\Exceptions\ResourceNotFoundException;

class UserController extends BaseController
{
    private UserManagementService $userManagementService;
    private AuthorizationService $authorizationService;

    public function __construct(
        ?UserManagementService $userManagementService = null,
        ?AuthorizationService $authorizationService = null
    ) {
        $this->userManagementService = $userManagementService
            ?? new UserManagementService();

        $this->authorizationService = $authorizationService
            ?? new AuthorizationService();
    }

    /**
     * GET /api/v1/users
     */
    public function index()
    {
        $page = (int) ($this->request->getGet('page') ?? 1);
        $perPage = (int) ($this->request->getGet('per_page') ?? 20);

        try {
            $result = $this->userManagementService->listUsers(
                $page,
                $perPage
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Users retrieved successfully.',
                'data' => $result['items'],
                'pagination' => $result['pagination'],
            ]);
        } catch (Throwable $exception) {
            log_message('error', 'User listing failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->serverError();
        }
    }

    /**
     * GET /api/v1/users/{id}
     */
    public function show(int $id)
    {
        try {
            $user = $this->userManagementService->getUser($id);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'User retrieved successfully.',
                'data' => $user,
            ]);
        } catch (ResourceNotFoundException $exception) {
            return $this->notFound('User not found.');
        } catch (Throwable $exception) {
            log_message('error', 'User retrieval failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->serverError();
        }
    }

    /**
     * POST /api/v1/users
     */
    public function create()
    {
        $data = $this->request->getJSON(true);

        if (! is_array($data)) {
            return $this->badRequest('A valid JSON request body is required.');
        }

        // Assigning roles is a separate privilege from creating users.
        // This prevents someone from bypassing the Super Admin assignment restriction using whitespace around a role slug.
        $roles = array_map(
            static fn ($role) => is_string($role) ? trim($role) : $role,
            $roles
        );

        if (! is_array($roles)) {
            return $this->badRequest('The roles field must be an array.');
        }

        if ($roles !== [] && ! $this->currentUserHasPermission('roles.manage')) {
            return $this->forbidden();
        }

        if (
            in_array('super-admin', $roles, true)
            && ! $this->currentUserHasRole('super-admin')
        ) {
            return $this->forbidden(
                'Only a Super Admin can assign the Super Admin role.'
            );
        }

        try {
            $user = $this->userManagementService->createUser(
                $data,
                $this->currentUserId(),
                $this->auditContext()
            );

            return $this->response
                ->setStatusCode(201)
                ->setJSON([
                    'success' => true,
                    'message' => 'User created successfully.',
                    'data' => $user,
                ]);
        } catch (InvalidArgumentException $exception) {
            return $this->unprocessable($exception->getMessage());
        } catch (Throwable $exception) {
            log_message('error', 'User creation failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->serverError();
        }
    }

    /**
     * PUT /api/v1/users/{id}
     */
    public function update(int $id)
    {
        $data = $this->request->getJSON(true);

        if (! is_array($data)) {
            return $this->badRequest('A valid JSON request body is required.');
        }

        try {
            $user = $this->userManagementService->updateUser(
                $id,
                $data,
                $this->currentUserId(),
                $this->auditContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'User updated successfully.',
                'data' => $user,
            ]);
        } catch (InvalidArgumentException $exception) {
            return $this->unprocessable($exception->getMessage());
        } catch (ResourceNotFoundException $exception) {
            return $this->notFound('User not found.');
        } catch (Throwable $exception) {
            log_message('error', 'User update failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->serverError();
        }
    }

    /**
     * PATCH /api/v1/users/{id}/deactivate
     */
    public function deactivate(int $id)
    {
        $currentUserId = $this->currentUserId();

        if ($currentUserId === $id) {
            return $this->forbidden('You cannot deactivate your own account.');
        }

        try {
            $user = $this->userManagementService->deactivateUser(
                $id,
                $this->currentUserId(),
                $this->auditContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'User deactivated successfully.',
                'data' => $user,
            ]);
        } catch (ResourceNotFoundException $exception) {
            return $this->notFound('User not found.');
        } catch (Throwable $exception) {
            log_message('error', 'User deactivation failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->serverError();
        }
    }

    /**
     * PUT /api/v1/users/{id}/roles
     */
    public function assignRoles(int $id)
    {
        $data = $this->request->getJSON(true);

        if (! is_array($data) || ! isset($data['roles']) || ! is_array($data['roles'])) {
            return $this->badRequest(
                'A roles array is required.'
            );
        }

        $roles = $data['roles'];

        if (
            in_array('super-admin', $roles, true)
            && ! $this->currentUserHasRole('super-admin')
        ) {
            return $this->forbidden(
                'Only a Super Admin can assign the Super Admin role.'
            );
        }

        if ($this->currentUserId() === $id) {
            return $this->forbidden(
                'You cannot change your own role assignments.'
            );
        }

        try {
            $user = $this->userManagementService->assignRoles(
                $id,
                $roles,
                $this->currentUserId(),
                $this->auditContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'User roles updated successfully.',
                'data' => $user,
            ]);
        } catch (InvalidArgumentException $exception) {
            return $this->unprocessable($exception->getMessage());
        } catch (ResourceNotFoundException $exception) {
            return $this->notFound('User not found.');
        } catch (Throwable $exception) {
            log_message('error', 'Role assignment failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->serverError();
        }
    }

    private function currentUserId(): int
    {
        return (int) $this->request->getServer('AUTHENTICATED_USER_ID');
    }

    private function currentUserHasPermission(string $permission): bool
    {
        return $this->authorizationService->hasPermission(
            $this->currentUserId(),
            $permission
        );
    }

    private function currentUserHasRole(string $role): bool
    {
        return $this->authorizationService->hasRole(
            $this->currentUserId(),
            $role
        );
    }

    private function badRequest(string $message)
    {
        return $this->response
            ->setStatusCode(400)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }

    private function unprocessable(string $message)
    {
        return $this->response
            ->setStatusCode(422)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }

    private function forbidden(
        string $message = 'You do not have permission to perform this action.'
    ) {
        return $this->response
            ->setStatusCode(403)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }

    private function notFound(string $message)
    {
        return $this->response
            ->setStatusCode(404)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }

    private function serverError()
    {
        return $this->response
            ->setStatusCode(500)
            ->setJSON([
                'success' => false,
                'message' => 'An unexpected error occurred.',
            ]);
    }

    private function auditContext(): array
    {
        return [
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => substr(
                $this->request->getUserAgent()?->getAgentString() ?? '',
                0,
                512
            ),
        ];
    }
}