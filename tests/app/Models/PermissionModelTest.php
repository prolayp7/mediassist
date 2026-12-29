<?php

namespace App\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class PermissionModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private PermissionModel $permissionModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->permissionModel = new PermissionModel();
    }

    public function testFindBySlugReturnsExistingPermission(): void
    {
        $this->db->table('permissions')->insert([
            'name'   => 'View Appointments',
            'slug'   => 'appointments.view',
            'module' => 'appointments',
        ]);

        $permission = $this->permissionModel->findBySlug(
            'appointments.view'
        );

        $this->assertIsArray($permission);
        $this->assertSame('appointments.view', $permission['slug']);
    }

    public function testFindBySlugReturnsNullForUnknownPermission(): void
    {
        $permission = $this->permissionModel->findBySlug(
            'unknown.permission'
        );

        $this->assertNull($permission);
    }

    public function testGetRolePermissionsReturnsAssignedPermissions(): void
    {
        $this->db->table('roles')->insert([
            'name' => 'Doctor',
            'slug' => 'doctor',
        ]);

        $roleId = $this->db->insertID();

        $this->db->table('permissions')->insert([
            'name'   => 'View Appointments',
            'slug'   => 'appointments.view',
            'module' => 'appointments',
        ]);

        $permissionId = $this->db->insertID();

        $this->db->table('role_permissions')->insert([
            'role_id'       => $roleId,
            'permission_id' => $permissionId,
        ]);

        $permissions = $this->permissionModel->getRolePermissions($roleId);

        $this->assertCount(1, $permissions);
        $this->assertSame('appointments.view', $permissions[0]['slug']);
    }

    public function testGetRolePermissionsReturnsEmptyArrayWithoutAssignments(): void
    {
        $permissions = $this->permissionModel->getRolePermissions(99999);

        $this->assertSame([], $permissions);
    }

    public function testGetUserPermissionsReturnsAssignedPermissions(): void
    {
        $this->db->table('users')->insert([
            'name'          => 'Test Doctor',
            'email'         => 'doctor@example.com',
            'password_hash' => password_hash(
                'Password123!',
                PASSWORD_DEFAULT
            ),
            'status'        => 'active',
        ]);

        $userId = $this->db->insertID();

        $this->db->table('roles')->insert([
            'name' => 'Doctor',
            'slug' => 'doctor',
        ]);

        $roleId = $this->db->insertID();

        $this->db->table('permissions')->insert([
            'name'   => 'View Appointments',
            'slug'   => 'appointments.view',
            'module' => 'appointments',
        ]);

        $permissionId = $this->db->insertID();

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
        ]);

        $this->db->table('role_permissions')->insert([
            'role_id'       => $roleId,
            'permission_id' => $permissionId,
        ]);

        $permissions = $this->permissionModel->getUserPermissions($userId);

        $this->assertCount(1, $permissions);
        $this->assertSame(
            'appointments.view',
            $permissions[0]['slug']
        );
    }

    public function testGetUserPermissionsDoesNotReturnDuplicates(): void
    {
        $this->db->table('users')->insert([
            'name'          => 'Multi Role User',
            'email'         => 'multi@example.com',
            'password_hash' => password_hash(
                'Password123!',
                PASSWORD_DEFAULT
            ),
            'status'        => 'active',
        ]);

        $userId = $this->db->insertID();

        $roleIds = [];

        foreach (['doctor', 'admin'] as $slug) {
            $this->db->table('roles')->insert([
                'name' => ucfirst($slug),
                'slug' => $slug,
            ]);

            $roleIds[] = $this->db->insertID();
        }

        $this->db->table('permissions')->insert([
            'name'   => 'View Appointments',
            'slug'   => 'appointments.view',
            'module' => 'appointments',
        ]);

        $permissionId = $this->db->insertID();

        foreach ($roleIds as $roleId) {
            $this->db->table('user_roles')->insert([
                'user_id' => $userId,
                'role_id' => $roleId,
            ]);

            $this->db->table('role_permissions')->insert([
                'role_id'       => $roleId,
                'permission_id' => $permissionId,
            ]);
        }

        $permissions = $this->permissionModel->getUserPermissions($userId);

        $this->assertCount(1, $permissions);
    }
}
