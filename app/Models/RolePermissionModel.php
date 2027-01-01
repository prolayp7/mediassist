<?php

namespace App\Models;

use CodeIgniter\Model;

class RolePermissionModel extends Model
{
    protected $table            = 'role_permissions';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'role_id',
        'permission_id',
    ];

    protected $useTimestamps = false;

    /**
     * Assign permission to a role.
     */
    public function assignPermission(
        int $roleId,
        int $permissionId
    ): bool {
        $existing = $this->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->first();

        if ($existing) {
            return true;
        }

        $this->db->transBegin();

        try {
            $inserted = $this->insert([
                'role_id'       => $roleId,
                'permission_id' => $permissionId,
                'created_at'    => date('Y-m-d H:i:s'),
            ], true);

            if (! $inserted) {
                throw new \RuntimeException(
                    'Unable to assign role permission.'
                );
            }

            $this->invalidateUsersForRole($roleId);

            if (! $this->db->transCommit()) {
                throw new \RuntimeException(
                    'Unable to commit role permission assignment.'
                );
            }

            return true;
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    /**
     * Remove permission from a role.
     */
    public function removePermission(
        int $roleId,
        int $permissionId
    ): bool {
        $existing = $this->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->first();

        if (! $existing) {
            return true;
        }

        $this->db->transBegin();

        try {
            $deleted = $this->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->delete();

            if ($deleted === false) {
                throw new \RuntimeException(
                    'Unable to remove role permission.'
                );
            }

            $this->invalidateUsersForRole($roleId);

            if (! $this->db->transCommit()) {
                throw new \RuntimeException(
                    'Unable to commit role permission removal.'
                );
            }

            return true;
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function invalidateUsersForRole(int $roleId): void
    {
        $assignments = $this->db->table('user_roles')
            ->select('user_id')
            ->where('role_id', $roleId)
            ->get()
            ->getResultArray();

        $userIds = array_values(array_unique(
            array_map(
                static fn (array $row): int => (int) $row['user_id'],
                $assignments
            )
        ));

        if ($userIds === []) {
            return;
        }

        $updated = $this->db->table('users')
            ->whereIn('id', $userIds)
            ->set(
                'token_version',
                'COALESCE(token_version, 0) + 1',
                false
            )
            ->update();

        if ($updated === false) {
            throw new \RuntimeException(
                'Unable to invalidate users after role-permission change.'
            );
        }
    }
}