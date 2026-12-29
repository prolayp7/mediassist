<?php

namespace App\Models;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class UserModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private UserModel $userModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userModel = new UserModel();
    }

    public function testFindByEmailReturnsExistingUser(): void
    {
        $this->db->table('users')->insert([
            'name'          => 'Test Patient',
            'email'         => 'patient@example.com',
            'password_hash' => password_hash(
                'TestPassword123!',
                PASSWORD_DEFAULT
            ),
            'status'        => 'active',
        ]);

        $user = $this->userModel->findByEmail(
            'patient@example.com'
        );

        $this->assertIsArray($user);
        $this->assertSame('patient@example.com', $user['email']);
    }

    public function testFindByEmailReturnsNullForUnknownEmail(): void
    {
        $user = $this->userModel->findByEmail(
            'unknown@example.com'
        );

        $this->assertNull($user);
    }

    public function testFindActiveByEmailReturnsActiveUser(): void
    {
        $this->db->table('users')->insert([
            'name'          => 'Active Patient',
            'email'         => 'active@example.com',
            'password_hash' => password_hash(
                'TestPassword123!',
                PASSWORD_DEFAULT
            ),
            'status'        => 'active',
        ]);

        $user = $this->userModel->findActiveByEmail(
            'active@example.com'
        );

        $this->assertNotNull($user);
        $this->assertSame('active', $user['status']);
    }

    public function testFindActiveByEmailDoesNotReturnInactiveUser(): void
    {
        $this->db->table('users')->insert([
            'name'          => 'Inactive Patient',
            'email'         => 'inactive@example.com',
            'password_hash' => password_hash(
                'TestPassword123!',
                PASSWORD_DEFAULT
            ),
            'status'        => 'inactive',
        ]);

        $user = $this->userModel->findActiveByEmail(
            'inactive@example.com'
        );

        $this->assertNull($user);
    }

    public function testFindPublicByIdDoesNotReturnPasswordHash(): void
    {
        $this->db->table('users')->insert([
            'name'          => 'Public Patient',
            'email'         => 'public@example.com',
            'password_hash' => password_hash(
                'TestPassword123!',
                PASSWORD_DEFAULT
            ),
            'status'        => 'active',
        ]);

        $userId = $this->db->insertID();

        $user = $this->userModel->findPublicById($userId);

        $this->assertIsArray($user);
        $this->assertArrayNotHasKey('password_hash', $user);
        $this->assertSame('Public Patient', $user['name']);
    }
}