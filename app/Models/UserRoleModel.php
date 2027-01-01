<?php

namespace App\Models;

use CodeIgniter\Model;

class UserRoleModel extends Model
{
    protected $table            = 'user_roles';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'user_id',
        'role_id',
    ];

    protected $useTimestamps = false;

    /**
     * Assign a role to a user.
     */
    public function assignRole(int $userId, int $roleId): bool
    {
        $existing = $this->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->first();

        if ($existing) {
            return true;
        }

        $this->db->transBegin();

        try {
            $inserted = $this->insert([
                'user_id'    => $userId,
                'role_id'    => $roleId,
                'created_at' => date('Y-m-d H:i:s'),
            ], true);

            if (! $inserted) {
                throw new \RuntimeException(
                    'Unable to assign role.'
                );
            }

            $this->invalidateUser($userId);

            if (! $this->db->transCommit()) {
                throw new \RuntimeException(
                    'Unable to commit role assignment.'
                );
            }

            return true;
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    /**
     * Remove a role from a user.
     */
    public function removeRole(int $userId, int $roleId): bool
    {
        $existing = $this->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->first();

        if (! $existing) {
            return true;
        }

        $this->db->transBegin();

        try {
            $deleted = $this->where('user_id', $userId)
                ->where('role_id', $roleId)
                ->delete();

            if ($deleted === false) {
                throw new \RuntimeException(
                    'Unable to remove role.'
                );
            }

            $this->invalidateUser($userId);

            if (! $this->db->transCommit()) {
                throw new \RuntimeException(
                    'Unable to commit role removal.'
                );
            }

            return true;
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function invalidateUser(int $userId): void
    {
        $updated = $this->db->table('users')
            ->where('id', $userId)
            ->set(
                'token_version',
                'COALESCE(token_version, 0) + 1',
                false
            )
            ->update();

        if ($updated === false) {
            throw new \RuntimeException(
                'Unable to invalidate user after role change.'
            );
        }
    }
}