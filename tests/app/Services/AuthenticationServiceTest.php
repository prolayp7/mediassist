<?php

namespace Tests\App\Services;

use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Models\UserModel;
use App\Services\AuthenticationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class AuthenticationServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private AuthenticationService $authenticationService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authenticationService = new AuthenticationService(
            new UserModel(),
            new RoleModel(),
            new PermissionModel()
        );
    }

    private function createUser(
        string $email = 'patient@example.com',
        string $password = 'Password123!',
        string $status = 'active'
    ): int {
        $this->db->table('users')->insert([
            'name'          => 'Test Patient',
            'email'         => $email,
            'password_hash' => password_hash(
                $password,
                PASSWORD_DEFAULT
            ),
            'status'        => $status,
        ]);

        return (int) $this->db->insertID();
    }

    public function testAuthenticateReturnsUserForValidCredentials(): void
    {
        $this->createUser();

        $result = $this->authenticationService->authenticate(
            'patient@example.com',
            'Password123!'
        );

        $this->assertIsArray($result);
        $this->assertSame(
            'patient@example.com',
            $result['user']['email']
        );
    }

    public function testAuthenticateReturnsNullForInvalidEmail(): void
    {
        $result = $this->authenticationService->authenticate(
            'unknown@example.com',
            'Password123!'
        );

        $this->assertNull($result);
    }

    public function testAuthenticateReturnsNullForInvalidPassword(): void
    {
        $this->createUser();

        $result = $this->authenticationService->authenticate(
            'patient@example.com',
            'WrongPassword123!'
        );

        $this->assertNull($result);
    }

    public function testAuthenticateReturnsNullForInactiveUser(): void
    {
        $this->createUser(
            'inactive@example.com',
            'Password123!',
            'inactive'
        );

        $result = $this->authenticationService->authenticate(
            'inactive@example.com',
            'Password123!'
        );

        $this->assertNull($result);
    }

    public function testAuthenticateDoesNotReturnPasswordHash(): void
    {
        $this->createUser();

        $result = $this->authenticationService->authenticate(
            'patient@example.com',
            'Password123!'
        );

        $this->assertIsArray($result);

        $this->assertArrayNotHasKey(
            'password_hash',
            $result['user']
        );
    }
}