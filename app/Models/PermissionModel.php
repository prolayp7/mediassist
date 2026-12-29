<?php

namespace App\Models;

use CodeIgniter\Model;

class PermissionModel extends Model
{
    protected $table            = 'permissions';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'name',
        'slug',
        'module',
        'description',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find permission using slug.
     */
    public function findBySlug(string $slug): ?array
    {
        return $this->where('slug', $slug)->first();
    }

    /**
     * Get permissions assigned to a role.
     */
    public function getRolePermissions(int $roleId): array
    {
        return $this->select('permissions.*')
            ->join(
                'role_permissions',
                'role_permissions.permission_id = permissions.id'
            )
            ->where('role_permissions.role_id', $roleId)
            ->findAll();
    }

    /**
     * Get permissions assigned to a user through their roles.
     */
    public function getUserPermissions(int $userId): array
    {
        return $this->distinct()
            ->select('permissions.*')
            ->join(
                'role_permissions',
                'role_permissions.permission_id = permissions.id'
            )
            ->join(
                'user_roles',
                'user_roles.role_id = role_permissions.role_id'
            )
            ->where('user_roles.user_id', $userId)
            ->findAll();
    }
}