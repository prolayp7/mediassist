<?php

namespace App\Services;

use App\Models\{PermissionModel,RoleModel,UserModel,UserRoleModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use Throwable;
use App\Exceptions\ResourceNotFoundException;
use App\Services\AuditLogService;

class UserManagementService
{
    private UserModel $userModel;
    private RoleModel $roleModel;
    private UserRoleModel $userRoleModel;
    private BaseConnection $db;
    private AuditLogService $auditLogService;

    public function __construct(
        ?UserModel $userModel = null,
        ?RoleModel $roleModel = null,
        ?UserRoleModel $userRoleModel = null,
        ?BaseConnection $db = null,
        ?AuditLogService $auditLogService = null
    ) {
        $this->userModel = $userModel ?? new UserModel();
        $this->roleModel = $roleModel ?? new RoleModel();
        $this->userRoleModel = $userRoleModel ?? new UserRoleModel();
        $this->db = $db ?? Database::connect();
        $this->auditLogService = $auditLogService ?? new AuditLogService();
    }

    /**
     * Return a paginated list of users without password hashes.
     */
    public function listUsers(int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        $builder = $this->db->table('users');

        $total = $builder->countAllResults();

        $users = $this->db->table('users')
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'status',
                'email_verified_at',
                'created_at',
                'updated_at',
            ])
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        foreach ($users as &$user) {
            $user['roles'] = $this->getRoleSlugs((int) $user['id']);
        }
        unset($user);

        return [
            'items' => $users,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * Return one user with their assigned roles.
     */
    public function getUser(int $userId): array
    {
        $this->validateUserId($userId);

        $user = $this->userModel->findPublicById($userId);

        if ($user === null) {
            throw new ResourceNotFoundException('User not found.');
        }

        $user['roles'] = $this->getRoleSlugs($userId);

        return $user;
    }

    /**
     * Create a user and optionally assign initial roles.
     */
    public function createUser(array $data,?int $actorUserId = null,array $auditContext = []): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $phone = isset($data['phone']) ? trim((string) $data['phone']) : null;
        $roles = $this->normalizeRoleSlugs($data['roles'] ?? []);

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('A valid name is required.');
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        if (strlen($password) < 12) {
            throw new InvalidArgumentException(
                'Password must contain at least 12 characters.'
            );
        }

        if ($this->userModel->findByEmail($email) !== null) {
            throw new InvalidArgumentException('A user with this email already exists.');
        }

        $this->validateRolesExist($roles);

        $this->db->transBegin();

        try {
            $userId = $this->userModel->insert([
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'phone' => $phone !== '' ? $phone : null,
                'status' => 'active',
            ], true);

            if (! $userId) {
                throw new ResourceNotFoundException('Unable to create user.');
            }

            foreach ($roles as $roleSlug) {
                $role = $this->roleModel->findBySlug($roleSlug);

                $this->userRoleModel->assignRole(
                    (int) $userId,
                    (int) $role['id']
                );
            }

            $this->auditLogService->record(
                actorUserId: $actorUserId,
                action: 'user.created',
                entityType: 'user',
                entityId: (int) $userId,
                newValues: [
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'status' => 'active',
                    'roles' => $roles,
                ],
                metadata: $auditContext,
            );

            $this->db->transCommit();

            return $this->getUser((int) $userId);
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    /**
     * Update a user's basic profile information.
     * Password changes should use a separate authenticated workflow.
     */
    public function updateUser(int $userId,
    array $data,
    ?int $actorUserId = null,
    array $auditContext = []): array
    {
        $this->validateUserId($userId);
        $this->getUser($userId);
        $oldUser = $this->getUser($userId);

        $this->db->transBegin();

        try{
            $allowedFields = ['name', 'email', 'phone'];
            $updates = array_intersect_key($data, array_flip($allowedFields));

            if ($updates === []) {
                throw new InvalidArgumentException('No supported fields were provided.');
            }

            if (array_key_exists('name', $updates)) {
                $updates['name'] = trim((string) $updates['name']);

                if ($updates['name'] === '' || mb_strlen($updates['name']) > 150) {
                    throw new InvalidArgumentException('A valid name is required.');
                }
            }

            if (array_key_exists('email', $updates)) {
                $updates['email'] = strtolower(trim((string) $updates['email']));

                if (
                    ! filter_var($updates['email'], FILTER_VALIDATE_EMAIL)
                    || mb_strlen($updates['email']) > 255
                ) {
                    throw new InvalidArgumentException('A valid email address is required.');
                }

                $existingUser = $this->userModel->findByEmail($updates['email']);

                if ($existingUser !== null && (int) $existingUser['id'] !== $userId) {
                    throw new InvalidArgumentException(
                        'Another user already uses this email address.'
                    );
                }
            }

            if (array_key_exists('phone', $updates)) {
                $updates['phone'] = trim((string) $updates['phone']);
                $updates['phone'] = $updates['phone'] !== ''
                    ? $updates['phone']
                    : null;
            }

            if (! $this->userModel->update($userId, $updates)) {
                throw new ResourceNotFoundException('Unable to update user.');
            }

            $this->auditLogService->record(
                actorUserId: $actorUserId,
                action: 'user.updated',
                entityType: 'user',
                entityId: $userId,
                oldValues: array_intersect_key(
                    $oldUser,
                    array_flip(array_keys($updates))
                ),
                newValues: $updates,
                metadata: $auditContext,
            );

            return $this->getUser($userId);
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        
    }

    /**
     * Deactivate a user without deleting historical records.
     */
    public function deactivateUser(
    int $userId,
    ?int $actorUserId = null,
    array $auditContext = []
): array {
    $this->validateUserId($userId);

    $oldUser = $this->getUser($userId);

    if ($oldUser['status'] === 'inactive') {
        throw new InvalidArgumentException('User is already inactive.');
    }

    $this->db->transBegin();

    try {
        if (! $this->userModel->update($userId, [
            'status' => 'inactive',
        ])) {
            throw new RuntimeException('Unable to deactivate user.');
        }

        $this->auditLogService->record(
            actorUserId: $actorUserId,
            action: 'user.deactivated',
            entityType: 'user',
            entityId: $userId,
            oldValues: [
                'status' => $oldUser['status'],
            ],
            newValues: [
                'status' => 'inactive',
            ],
            metadata: $auditContext,
        );

        $this->db->transCommit();

        return $this->getUser($userId);
    } catch (Throwable $exception) {
        $this->db->transRollback();
        throw $exception;
    }
}


    /**
     * Replace all role assignments for a user.
     */
    public function assignRoles(int $userId,
    array $roleSlugs,
    ?int $actorUserId = null,
    array $auditContext = []): array
    {
        $this->validateUserId($userId);
        $this->getUser($userId);
        $oldRoles = $this->getRoleSlugs($userId);

        $roleSlugs = $this->normalizeRoleSlugs($roleSlugs);
        $this->validateRolesExist($roleSlugs);

        $normalizedOldRoles = array_values($oldRoles);
        $normalizedNewRoles = array_values($roleSlugs);
        sort($normalizedOldRoles);
        sort($normalizedNewRoles);

        // Avoid invalidating existing authorization for a no-op role update.
        if ($normalizedOldRoles === $normalizedNewRoles) {
            return $this->getUser($userId);
        }

        $this->db->transBegin();

        try {
            $deleted = $this->db->table('user_roles')
                ->where('user_id', $userId)
                ->delete();

            if ($deleted === false) {
                throw new \RuntimeException(
                    'Unable to remove existing role assignments.'
                );
            }

            foreach ($roleSlugs as $roleSlug) {
                $role = $this->roleModel->findBySlug($roleSlug);

                $inserted = $this->db->table('user_roles')->insert([
                    'user_id' => $userId,
                    'role_id' => (int) $role['id'],
                    'created_at' => date('Y-m-d H:i:s'),
                ]);

                if (! $inserted) {
                    throw new \RuntimeException(
                        'Unable to assign replaced role.'
                    );
                }
            }

            // Role changes invalidate previously issued application/RAG context.
            $invalidated = $this->db->table('users')
                ->where('id', $userId)
                ->set(
                    'token_version',
                    'COALESCE(token_version, 0) + 1',
                    false
                )
                ->update();

            if ($invalidated === false) {
                throw new \RuntimeException(
                    'Unable to invalidate user after role replacement.'
                );
            }

            $this->auditLogService->record(
                actorUserId: $actorUserId,
                action: 'user.roles_updated',
                entityType: 'user',
                entityId: $userId,
                oldValues: [
                    'roles' => $oldRoles,
                ],
                newValues: [
                    'roles' => $roleSlugs,
                ],
                metadata: $auditContext,
            );

            $this->db->transCommit();

            return $this->getUser($userId);
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function getRoleSlugs(int $userId): array
    {
        $roles = $this->roleModel->getUserRoles($userId);

        return array_values(array_unique(array_column($roles, 'slug')));
    }

    private function normalizeRoleSlugs(array $roles): array
    {
        $normalized = [];

        foreach ($roles as $role) {
            if (! is_string($role) || trim($role) === '') {
                throw new InvalidArgumentException('Role slugs must be non-empty strings.');
            }

            $normalized[] = trim($role);
        }

        return array_values(array_unique($normalized));
    }

    private function validateRolesExist(array $roleSlugs): void
    {
        foreach ($roleSlugs as $roleSlug) {
            if ($this->roleModel->findBySlug($roleSlug) === null) {
                throw new InvalidArgumentException(
                    "Unknown role: {$roleSlug}"
                );
            }
        }
    }

    private function validateUserId(int $userId): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A valid user ID is required.');
        }
    }
}