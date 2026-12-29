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

        return $this->insert([
            'user_id'    => $userId,
            'role_id'    => $roleId,
            'created_at' => date('Y-m-d H:i:s'),
        ]) !== false;
    }

    /**
     * Remove a role from a user.
     */
    public function removeRole(int $userId, int $roleId): bool
    {
        return $this->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->delete() !== false;
    }
}