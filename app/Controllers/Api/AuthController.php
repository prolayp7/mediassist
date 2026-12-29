<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\AuthenticationService;
use CodeIgniter\HTTP\ResponseInterface;

class AuthController extends BaseController
{
    private AuthenticationService $authenticationService;

    public function __construct()
    {
        $this->authenticationService = new AuthenticationService();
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

        // Validate request data.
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

        // Authenticate user.
        $result = $this->authenticationService->authenticate(
            $payload['email'],
            $payload['password']
        );

        if ($result === null) {
            return $this->response
                ->setStatusCode(401)
                ->setJSON([
                    'success' => false,
                    'message' => 'Invalid email or password.',
                ]);
        }

        return $this->response
            ->setStatusCode(200)
            ->setJSON([
                'success' => true,
                'message' => 'Login successful.',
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

        $roleModel = new \App\Models\RoleModel();
        $permissionModel = new \App\Models\PermissionModel();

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
}