<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddRagKnowledgePermissions extends Migration
{
    private const PERMISSIONS = [
        'knowledge.manage' => [
            'name' => 'Manage Knowledge Base',
            'module' => 'knowledge',
            'description' => 'Upload, approve, reject, re-index and delete knowledge documents.',
        ],
        'knowledge.query' => [
            'name' => 'Query Knowledge Base',
            'module' => 'knowledge',
            'description' => 'Query approved general knowledge documents.',
        ],
        'knowledge.query.staff' => [
            'name' => 'Query Staff Knowledge Base',
            'module' => 'knowledge',
            'description' => 'Query approved staff-scoped knowledge documents.',
        ],
    ];

    public function up()
    {
        $now = date('Y-m-d H:i:s');
        $changedRoleIds = [];

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin RAG knowledge permission migration.'
            );
        }

        try {
            $permissionIds = [];

            foreach (self::PERMISSIONS as $slug => $definition) {
                $permissionIds[$slug] = $this->ensurePermission(
                    $slug,
                    $definition,
                    $now
                );
            }

            $roles = [];

            foreach (
                ['super-admin', 'admin', 'doctor', 'patient'] as $roleSlug
            ) {
                $role = $this->db->table('roles')
                    ->where('slug', $roleSlug)
                    ->get()
                    ->getRowArray();

                if ($role !== null) {
                    $roles[$roleSlug] = (int) $role['id'];
                }
            }

        // Remove knowledge.manage from every non-Superadmin role.
        $managePermissionId = $permissionIds['knowledge.manage'];

        $nonSuperAdminRoles = $this->db->table('roles')
            ->where('slug !=', 'super-admin')
            ->get()
            ->getResultArray();

        foreach ($nonSuperAdminRoles as $role) {
            $roleId = (int) $role['id'];

            if (
                $this->removeAssignment(
                    $roleId,
                    $managePermissionId,
                    $now
                )
            ) {
                $changedRoleIds[$roleId] = true;
            }
        }

        // Superadmin receives every RAG permission.
        if (isset($roles['super-admin'])) {
            foreach (array_keys(self::PERMISSIONS) as $slug) {
                if (
                    $this->ensureAssignment(
                        $roles['super-admin'],
                        $permissionIds[$slug],
                        $now
                    )
                ) {
                    $changedRoleIds[$roles['super-admin']] = true;
                }
            }
        }

        // Admin receives general and staff query permissions.
        if (isset($roles['admin'])) {
            foreach (
                ['knowledge.query', 'knowledge.query.staff']
                as $slug
            ) {
                if (
                    $this->ensureAssignment(
                        $roles['admin'],
                        $permissionIds[$slug],
                        $now
                    )
                ) {
                    $changedRoleIds[$roles['admin']] = true;
                }
            }
        }

        // Doctor receives general and staff query permissions.
        if (isset($roles['doctor'])) {
            foreach (
                ['knowledge.query', 'knowledge.query.staff']
                as $slug
            ) {
                if (
                    $this->ensureAssignment(
                        $roles['doctor'],
                        $permissionIds[$slug],
                        $now
                    )
                ) {
                    $changedRoleIds[$roles['doctor']] = true;
                }
            }
        }

        // Patient receives general query only.
        if (isset($roles['patient'])) {
            if (
                $this->ensureAssignment(
                    $roles['patient'],
                    $permissionIds['knowledge.query'],
                    $now
                )
            ) {
                $changedRoleIds[$roles['patient']] = true;
            }

            if (
                $this->removeAssignment(
                    $roles['patient'],
                    $permissionIds['knowledge.query.staff'],
                    $now
                )
            ) {
                $changedRoleIds[$roles['patient']] = true;
            }
        }

        // Removed/added permissions invalidate existing authorization.
            $this->invalidateUsersForRoles(array_keys($changedRoleIds));

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to migrate RAG knowledge permissions.'
                );
            }
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    public function down()
    {
        $changedRoleIds = [];

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin RAG knowledge permission rollback.'
            );
        }

        try {
            foreach (array_keys(self::PERMISSIONS) as $slug) {
                $permission = $this->db->table('permissions')
                    ->where('slug', $slug)
                    ->get()
                    ->getRowArray();

                if ($permission === null) {
                    continue;
                }

                $permissionId = (int) $permission['id'];

                $assignments = $this->db->table('role_permissions')
                    ->where('permission_id', $permissionId)
                    ->get()
                    ->getResultArray();

                foreach ($assignments as $assignment) {
                    $changedRoleIds[(int) $assignment['role_id']] = true;
                }

                $this->db->table('role_permissions')
                    ->where('permission_id', $permissionId)
                    ->delete();

                $this->db->table('permissions')
                    ->where('id', $permissionId)
                    ->delete();
            }

            $this->invalidateUsersForRoles(array_keys($changedRoleIds));

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to roll back RAG knowledge permissions.'
                );
            }
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function ensurePermission(
        string $slug,
        array $definition,
        string $now
    ): int {
        $permission = $this->db->table('permissions')
            ->where('slug', $slug)
            ->get()
            ->getRowArray();

        if ($permission !== null) {
            return (int) $permission['id'];
        }

        $inserted = $this->db->table('permissions')->insert([
            'name' => $definition['name'],
            'slug' => $slug,
            'module' => $definition['module'],
            'description' => $definition['description'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! $inserted) {
            throw new RuntimeException(
                "Unable to create {$slug} permission."
            );
        }

        return (int) $this->db->insertID();
    }

    private function ensureAssignment(
        int $roleId,
        int $permissionId,
        string $now
    ): bool {
        $existing = $this->db->table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return false;
        }

        $inserted = $this->db->table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'created_at' => $now,
        ]);

        if (! $inserted) {
            throw new RuntimeException(
                'Unable to create role-permission assignment.'
            );
        }

        return true;
    }

    private function removeAssignment(
        int $roleId,
        int $permissionId,
        string $now
    ): bool {
        $existing = $this->db->table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->get()
            ->getRowArray();

        if ($existing === null) {
            return false;
        }

        $deleted = $this->db->table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->delete();

        if ($deleted === false) {
            throw new RuntimeException(
                'Unable to remove role-permission assignment.'
            );
        }

        return true;
    }

    private function invalidateUsersForRoles(array $roleIds): void
    {
        foreach (array_unique($roleIds) as $roleId) {
            $assignments = $this->db->table('user_roles')
                ->select('user_id')
                ->where('role_id', (int) $roleId)
                ->get()
                ->getResultArray();

            $userIds = array_values(array_unique(
                array_map(
                    static fn (array $row): int => (int) $row['user_id'],
                    $assignments
                )
            ));

            if ($userIds === []) {
                continue;
            }

            $this->db->table('users')
                ->whereIn('id', $userIds)
                ->set(
                    'token_version',
                    'COALESCE(token_version, 0) + 1',
                    false
                )
                ->update();
        }
    }
}
