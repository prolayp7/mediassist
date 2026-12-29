<?php

namespace App\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class RoleModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private RoleModel $roleModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->roleModel = new RoleModel();
    }

    public function testFindBySlugReturnsExistingRole(): void
    {
        $this->db->table('roles')->insert([
            'name' => 'Doctor',
            'slug' => 'doctor',
            'description' => 'Doctor role',
        ]);

        $role = $this->roleModel->findBySlug('doctor');

        $this->assertIsArray($role);
        $this->assertSame('Doctor', $role['name']);
    }

    public function testFindBySlugReturnsNullForUnknownRole(): void
    {
        $role = $this->roleModel->findBySlug('unknown-role');

        $this->assertNull($role);
    }

    public function testGetUserRolesReturnsAssignedRoles(): void
    {
        $this->db->table('users')->insert([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);

        $userId = $this->db->insertID();

        $this->db->table('roles')->insert([
            'name' => 'Doctor',
            'slug' => 'doctor',
        ]);

        $roleId = $this->db->insertID();

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
        ]);

        $roles = $this->roleModel->getUserRoles($userId);

        $this->assertCount(1, $roles);
        $this->assertSame('doctor', $roles[0]['slug']);
    }

    public function testGetUserRolesReturnsEmptyArrayWhenNoRolesAssigned(): void
    {
        $roles = $this->roleModel->getUserRoles(99999);

        $this->assertSame([], $roles);
    }
}