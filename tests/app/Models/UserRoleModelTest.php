<?php

namespace App\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class UserRoleModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private UserRoleModel $userRoleModel;

    private int $userId;
    private int $roleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userRoleModel = new UserRoleModel();

        $this->db->table('users')->insert([
            'name' => 'Test User',
            'email' => 'user@example.com',
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);

        $this->userId = $this->db->insertID();

        $this->db->table('roles')->insert([
            'name' => 'Doctor',
            'slug' => 'doctor',
        ]);

        $this->roleId = $this->db->insertID();
    }

    public function testAssignRoleCreatesAssignment(): void
    {
        $result = $this->userRoleModel->assignRole(
            $this->userId,
            $this->roleId
        );

        $this->assertTrue($result);

        $this->assertSame(
            1,
            $this->db->table('user_roles')
                ->where('user_id', $this->userId)
                ->where('role_id', $this->roleId)
                ->countAllResults()
        );
    }

    public function testAssignRoleInvalidatesAuthorizationAndDuplicateDoesNot(): void
    {
        $this->assertTrue(
            $this->userRoleModel->assignRole(
                $this->userId,
                $this->roleId
            )
        );

        $user = $this->db->table('users')
            ->where('id', $this->userId)
            ->get()
            ->getRowArray();
        $this->assertSame(1, (int) $user['token_version']);

        $this->assertTrue(
            $this->userRoleModel->assignRole(
                $this->userId,
                $this->roleId
            )
        );

        $user = $this->db->table('users')
            ->where('id', $this->userId)
            ->get()
            ->getRowArray();
        $this->assertSame(1, (int) $user['token_version']);
    }

    public function testRemoveRoleInvalidatesAuthorization(): void
    {
        $this->userRoleModel->assignRole(
            $this->userId,
            $this->roleId
        );

        $this->assertTrue(
            $this->userRoleModel->removeRole(
                $this->userId,
                $this->roleId
            )
        );

        $user = $this->db->table('users')
            ->where('id', $this->userId)
            ->get()
            ->getRowArray();
        $this->assertSame(2, (int) $user['token_version']);

        $this->assertTrue(
            $this->userRoleModel->removeRole(
                $this->userId,
                $this->roleId
            )
        );

        $user = $this->db->table('users')
            ->where('id', $this->userId)
            ->get()
            ->getRowArray();
        $this->assertSame(2, (int) $user['token_version']);
    }

    public function testAssignRoleDoesNotCreateDuplicateAssignment(): void
    {
        $this->userRoleModel->assignRole(
            $this->userId,
            $this->roleId
        );

        $result = $this->userRoleModel->assignRole(
            $this->userId,
            $this->roleId
        );

        $this->assertTrue($result);

        $this->assertSame(
            1,
            $this->db->table('user_roles')
                ->where('user_id', $this->userId)
                ->where('role_id', $this->roleId)
                ->countAllResults()
        );
    }

    public function testRemoveRoleDeletesAssignment(): void
    {
        $this->userRoleModel->assignRole(
            $this->userId,
            $this->roleId
        );

        $result = $this->userRoleModel->removeRole(
            $this->userId,
            $this->roleId
        );

        $this->assertTrue($result);

        $this->assertSame(
            0,
            $this->db->table('user_roles')
                ->where('user_id', $this->userId)
                ->where('role_id', $this->roleId)
                ->countAllResults()
        );
    }
}