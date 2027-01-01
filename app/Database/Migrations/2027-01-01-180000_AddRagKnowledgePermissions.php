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
            $this->ensureMarkerTable();

            $permissionIds = [];

            foreach (self::PERMISSIONS as $slug => $definition) {
                $permissionInfo = $this->ensurePermission(
                    $slug,
                    $definition,
                    $now
                );
                $permissionIds[$slug] = $permissionInfo['id'];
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
            if ($this->db->tableExists('rag_permission_migration_changes')) {
                $changes = $this->db->table('rag_permission_migration_changes')
                    ->orderBy('id', 'DESC')
                    ->get()
                    ->getResultArray();

                foreach ($changes as $change) {
                    $changeType = (string) $change['change_type'];
                    $permissionId = $change['permission_id'] !== null
                        ? (int) $change['permission_id']
                        : null;
                    $roleId = $change['role_id'] !== null
                        ? (int) $change['role_id']
                        : null;

                    if (
                        $changeType === 'assignment_added'
                        && $roleId !== null
                        && $permissionId !== null
                    ) {
                        $changedRoleIds[$roleId] = true;
                        $deleted = $this->db->table('role_permissions')
                            ->where('role_id', $roleId)
                            ->where('permission_id', $permissionId)
                            ->delete();
                        if ($deleted === false) {
                            throw new RuntimeException(
                                'Unable to remove migrated role-permission assignment.'
                            );
                        }
                    }

                    if (
                        $changeType === 'assignment_removed'
                        && $roleId !== null
                        && $permissionId !== null
                    ) {
                        $role = $this->db->table('roles')
                            ->where('id', $roleId)
                            ->get()
                            ->getRowArray();
                        $permission = $permissionId !== null
                            ? $this->db->table('permissions')
                                ->where('id', $permissionId)
                                ->get()
                                ->getRowArray()
                            : null;

                        if ($role !== null && $permission !== null) {
                            $existing = $this->db->table('role_permissions')
                                ->where('role_id', $roleId)
                                ->where('permission_id', $permissionId)
                                ->get()
                                ->getRowArray();

                            if ($existing === null) {
                                $changedRoleIds[$roleId] = true;
                                $restored = $this->db->table('role_permissions')->insert([
                                    'role_id' => $roleId,
                                    'permission_id' => $permissionId,
                                    'created_at' => date('Y-m-d H:i:s'),
                                ]);
                                if (! $restored) {
                                    throw new RuntimeException(
                                        'Unable to restore pre-existing role-permission assignment.'
                                    );
                                }
                            }
                        }
                    }

                    if (
                        $changeType === 'permission_created'
                        && $permissionId !== null
                    ) {
                        $remainingAssignment = $this->db->table('role_permissions')
                            ->where('permission_id', $permissionId)
                            ->get()
                            ->getRowArray();

                        if ($remainingAssignment === null) {
                            $deleted = $this->db->table('permissions')
                                ->where('id', $permissionId)
                                ->delete();
                            if ($deleted === false) {
                                throw new RuntimeException(
                                    'Unable to remove permission created by migration.'
                                );
                            }
                        }
                    }
                }

                $this->forge->dropTable(
                    'rag_permission_migration_changes',
                    true
                );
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

    private function ensureMarkerTable(): void
    {
        if ($this->db->tableExists('rag_permission_migration_changes')) {
            return;
        }

        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'change_type' => [
                'type' => 'VARCHAR',
                'constraint' => 50,
            ],
            'permission_slug' => [
                'type' => 'VARCHAR',
                'constraint' => 150,
                'null' => true,
            ],
            'permission_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'role_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->createTable(
            'rag_permission_migration_changes',
            true
        );
    }

    private function ensurePermission(
        string $slug,
        array $definition,
        string $now
    ): array {
        $permission = $this->db->table('permissions')
            ->where('slug', $slug)
            ->get()
            ->getRowArray();

        if ($permission !== null) {
            return [
                'id' => (int) $permission['id'],
                'created' => false,
            ];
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

        $permissionId = (int) $this->db->insertID();

        $markerInserted = $this->db->table('rag_permission_migration_changes')->insert([
            'change_type' => 'permission_created',
            'permission_slug' => $slug,
            'permission_id' => $permissionId,
            'role_id' => null,
            'created_at' => $now,
        ]);

        if (! $markerInserted) {
            throw new RuntimeException(
                'Unable to record permission migration change.'
            );
        }

        return [
            'id' => $permissionId,
            'created' => true,
        ];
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

        $markerInserted = $this->db->table('rag_permission_migration_changes')->insert([
            'change_type' => 'assignment_added',
            'permission_slug' => null,
            'permission_id' => $permissionId,
            'role_id' => $roleId,
            'created_at' => $now,
        ]);

        if (! $markerInserted) {
            throw new RuntimeException(
                'Unable to record assignment migration change.'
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

        $markerInserted = $this->db->table('rag_permission_migration_changes')->insert([
            'change_type' => 'assignment_removed',
            'permission_slug' => null,
            'permission_id' => $permissionId,
            'role_id' => $roleId,
            'created_at' => $now,
        ]);

        if (! $markerInserted) {
            throw new RuntimeException(
                'Unable to record assignment removal migration change.'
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

            $updated =             $updated = $this->db->table('users')
                ->whereIn('id', $userIds)
                ->set(
                    'token_version',
                    'COALESCE(token_version, 0) + 1',
                    false
                )
                ->update();

            if ($updated === false) {
                throw new RuntimeException(
                    'Unable to invalidate users during RAG permission rollback.'
                );
            }

            if ($updated === false) {
                throw new RuntimeException(
                    'Unable to invalidate users during RAG permission migration.'
                );
            }
        }
    }
}
