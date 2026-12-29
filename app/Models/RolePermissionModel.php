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

        return $this->insert([
            'role_id'       => $roleId,
            'permission_id' => $permissionId,
            'created_at'    => date('Y-m-d H:i:s'),
        ]) !== false;
    }

    /**
     * Remove permission from a role.
     */
    public function removePermission(
        int $roleId,
        int $permissionId
    ): bool {
        return $this->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->delete() !== false;
    }
}