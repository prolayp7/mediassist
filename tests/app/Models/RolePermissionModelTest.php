<?php

namespace App\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class RolePermissionModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private RolePermissionModel $rolePermissionModel;

    private int $roleId;
    private int $permissionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rolePermissionModel = new RolePermissionModel();

        $this->db->table('roles')->insert([
            'name' => 'Doctor',
            'slug' => 'doctor',
        ]);

        $this->roleId = $this->db->insertID();

        $this->db->table('permissions')->insert([
            'name' => 'View Appointments',
            'slug' => 'appointments.view',
            'module' => 'appointments',
        ]);

        $this->permissionId = $this->db->insertID();
    }

    public function testAssignPermissionCreatesAssignment(): void
    {
        $result = $this->rolePermissionModel->assignPermission(
            $this->roleId,
            $this->permissionId
        );

        $this->assertTrue($result);

        $this->assertSame(
            1,
            $this->db->table('role_permissions')
                ->where('role_id', $this->roleId)
                ->where('permission_id', $this->permissionId)
                ->countAllResults()
        );
    }

    public function testAssignPermissionDoesNotCreateDuplicateAssignment(): void
    {
        $this->rolePermissionModel->assignPermission(
            $this->roleId,
            $this->permissionId
        );

        $result = $this->rolePermissionModel->assignPermission(
            $this->roleId,
            $this->permissionId
        );

        $this->assertTrue($result);

        $this->assertSame(
            1,
            $this->db->table('role_permissions')
                ->where('role_id', $this->roleId)
                ->where('permission_id', $this->permissionId)
                ->countAllResults()
        );
    }

    public function testAssignPermissionInvalidatesRoleUsersAndDuplicateDoesNot(): void
    {
        $this->db->table('users')->insert([
            'name' => 'Role Permission User',
            'email' => 'role-permission@test.local',
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $this->roleId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue(
            $this->rolePermissionModel->assignPermission(
                $this->roleId,
                $this->permissionId
            )
        );

        $user = $this->db->table('users')
            ->where('id', $userId)
            ->get()
            ->getRowArray();
        $this->assertSame(1, (int) $user['token_version']);

        $this->assertTrue(
            $this->rolePermissionModel->assignPermission(
                $this->roleId,
                $this->permissionId
            )
        );

        $user = $this->db->table('users')
            ->where('id', $userId)
            ->get()
            ->getRowArray();
        $this->assertSame(1, (int) $user['token_version']);
    }

    public function testRemovePermissionInvalidatesRoleUsers(): void
    {
        $this->db->table('users')->insert([
            'name' => 'Role Permission Removal User',
            'email' => 'role-permission-remove@test.local',
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);
        $userId = (int) $this->db->insertID();

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $this->roleId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->rolePermissionModel->assignPermission(
            $this->roleId,
            $this->permissionId
        );
        $this->rolePermissionModel->removePermission(
            $this->roleId,
            $this->permissionId
        );

        $user = $this->db->table('users')
            ->where('id', $userId)
            ->get()
            ->getRowArray();
        $this->assertSame(2, (int) $user['token_version']);
    }

    public function testRemovePermissionDeletesAssignment(): void
    {
        $this->rolePermissionModel->assignPermission(
            $this->roleId,
            $this->permissionId
        );

        $result = $this->rolePermissionModel->removePermission(
            $this->roleId,
            $this->permissionId
        );

        $this->assertTrue($result);

        $this->assertSame(
            0,
            $this->db->table('role_permissions')
                ->where('role_id', $this->roleId)
                ->where('permission_id', $this->permissionId)
                ->countAllResults()
        );
    }
}