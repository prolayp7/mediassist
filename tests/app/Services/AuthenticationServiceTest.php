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

        $jwtService = new \App\Services\JwtService(
            'mediassist-test-secret-key-at-least-32-characters',
            'https://mediassist.local',
            'mediassist-api',
            900,
            0
        );

        $this->authenticationService = new AuthenticationService(
            new UserModel(),
            new RoleModel(),
            new PermissionModel(),
            $jwtService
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

    public function testFilterAcceptsValidToken(): void
    {
        $jwtService = new JwtService(
            self::SECRET,
            'https://mediassist.local',
            'mediassist-api',
            900,
            0
        );

        $token = $this->jwtService->generateAccessToken(
            (int) $user['id'],
            (int) ($user['token_version'] ?? 0)
        );

        $filter = new AuthenticationFilter(
            $jwtService,
            new UserModel()
        );

        $request = service('request');
        $request->setHeader(
            'Authorization',
            'Bearer ' . $token['access_token']
        );

        $response = $filter->before($request);

        $this->assertNull($response);

        $authenticatedUser = $request->getServer(
            'AUTHENTICATED_USER'
        );

        $this->assertIsArray($authenticatedUser);
        $this->assertSame($this->userId, (int) $authenticatedUser['id']);
    }

    public function testAuthenticateReturnsRoleAndPermissionSlugs(): void
    {
        $userId = $this->createUser();

        $this->db->table('roles')->insert([
            'name' => 'Patient',
            'slug' => 'patient',
        ]);

        $roleId = (int) $this->db->insertID();

        $this->db->table('permissions')->insert([
            'name' => 'View Doctors',
            'slug' => 'doctors.view',
            'module' => 'doctors',
        ]);

        $permissionId = (int) $this->db->insertID();

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
        ]);

        $this->db->table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
        ]);

        $result = $this->authenticationService->authenticate(
            'patient@example.com',
            'Password123!'
        );

        $this->assertContains('patient', $result['roles']);
        $this->assertContains(
            'doctors.view',
            $result['permissions']
        );
    }


    public function testLogoutRevokesAccessToken(): void
    {
        $token = $this->jwtService->generateAccessToken(
            $this->testUserId
        );

        $this->jwtService->generateAccessToken(
            (int) $this->testUserId,
            (int) ($user['token_version'] ?? 0)
        );

        $result = $this->authenticationService->logout(
            $token['access_token']
        );

        $this->assertTrue($result);

        $this->assertTrue(
            $this->accessTokenRevocationModel->isRevoked(
                $this->jwtService->getTokenId(
                    $token['access_token']
                )
            )
        );
    }
}