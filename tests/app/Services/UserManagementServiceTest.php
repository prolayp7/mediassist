<?php

namespace Tests\App\Services;

use App\Models\RoleModel;
use App\Models\UserModel;
use App\Services\UserManagementService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use InvalidArgumentException;

class UserManagementServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private UserManagementService $service;
    private UserModel $userModel;
    private RoleModel $roleModel;

    private int $actorId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userModel = new UserModel();
        $this->roleModel = new RoleModel();

        $this->service = new UserManagementService();

        $this->actorId = (int) $this->userModel->insert([
            'name' => 'Test Administrator',
            'email' => 'admin@test.local',
            'password_hash' => password_hash(
                'AdminPassword123!',
                PASSWORD_DEFAULT
            ),
            'status' => 'active',
        ], true);

        $this->createRole('admin', 'Administrator');
        $this->createRole('doctor', 'Doctor');
        $this->createRole('patient', 'Patient');
    }

    public function testCreateUserSuccessfully(): void
    {
        $user = $this->service->createUser([
            'name' => 'Test Doctor',
            'email' => 'doctor@test.local',
            'password' => 'DoctorPassword123!',
            'phone' => '9876543210',
        ], $this->actorId);

        $this->assertSame('Test Doctor', $user['name']);
        $this->assertSame('doctor@test.local', $user['email']);
        $this->assertSame('active', $user['status']);

        $storedUser = $this->userModel->find($user['id']);

        $this->assertNotSame(
            'DoctorPassword123!',
            $storedUser['password_hash']
        );

        $this->assertTrue(
            password_verify(
                'DoctorPassword123!',
                $storedUser['password_hash']
            )
        );

        $this->assertAuditExists('user.created', (int) $user['id']);
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $this->createUser('existing@test.local');

        $this->expectException(InvalidArgumentException::class);

        $this->service->createUser([
            'name' => 'Duplicate User',
            'email' => 'existing@test.local',
            'password' => 'StrongPassword123!',
        ], $this->actorId);
    }

    public function testWeakPasswordIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->createUser([
            'name' => 'Weak Password User',
            'email' => 'weak@test.local',
            'password' => 'weak',
        ], $this->actorId);
    }

    public function testUnknownRoleIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->createUser([
            'name' => 'Invalid Role User',
            'email' => 'invalid-role@test.local',
            'password' => 'StrongPassword123!',
            'roles' => ['unknown-role'],
        ], $this->actorId);
    }

    public function testUpdateUserSuccessfully(): void
    {
        $userId = $this->createUser('update@test.local');

        $updated = $this->service->updateUser(
            $userId,
            [
                'name' => 'Updated Name',
            ],
            $this->actorId
        );

        $this->assertSame('Updated Name', $updated['name']);

        $this->assertAuditExists('user.updated', $userId);
    }

    public function testDeactivateUserSuccessfully(): void
    {
        $userId = $this->createUser('deactivate@test.local');

        $user = $this->service->deactivateUser(
            $userId,
            $this->actorId
        );

        $this->assertSame('inactive', $user['status']);

        $this->assertAuditExists('user.deactivated', $userId);
    }

    public function testAssignRolesNoOpDoesNotInvalidateAuthorization(): void
    {
        $userId = $this->createUser('roles-noop@test.local');

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $this->roleModel->findBySlug('doctor')['id'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->service->assignRoles(
            $userId,
            ['doctor'],
            $this->actorId
        );

        $user = $this->userModel->find($userId);
        $this->assertSame(0, (int) $user['token_version']);
    }

    public function testAssignRolesChangesInvalidateAuthorization(): void
    {
        $userId = $this->createUser('roles-change@test.local');

        $this->service->assignRoles(
            $userId,
            ['doctor'],
            $this->actorId
        );

        $user = $this->userModel->find($userId);
        $this->assertSame(1, (int) $user['token_version']);

        $this->service->assignRoles(
            $userId,
            [],
            $this->actorId
        );

        $user = $this->userModel->find($userId);
        $this->assertSame(2, (int) $user['token_version']);
    }

    public function testAssignRolesSuccessfully(): void
    {
        $userId = $this->createUser('roles@test.local');

        $user = $this->service->assignRoles(
            $userId,
            ['doctor', 'patient'],
            $this->actorId
        );

        $this->assertContains('doctor', $user['roles']);
        $this->assertContains('patient', $user['roles']);

        $this->assertAuditExists('user.roles_updated', $userId);
    }

    public function testListUsersReturnsPagination(): void
    {
        $this->createUser('list1@test.local');
        $this->createUser('list2@test.local');

        $result = $this->service->listUsers(1, 10);

        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertGreaterThanOrEqual(3, $result['pagination']['total']);

        foreach ($result['items'] as $user) {
            $this->assertArrayNotHasKey('password_hash', $user);
        }
    }

    public function testInvalidUserIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->getUser(0);
    }

    private function createUser(string $email): int
    {
        return (int) $this->userModel->insert([
            'name' => 'Test User',
            'email' => $email,
            'password_hash' => password_hash(
                'TestPassword123!',
                PASSWORD_DEFAULT
            ),
            'status' => 'active',
        ], true);
    }

    private function createRole(string $slug, string $name): int
    {
        $existing = $this->roleModel->findBySlug($slug);

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        return (int) $this->roleModel->insert([
            'name' => $name,
            'slug' => $slug,
            'description' => $name . ' role',
        ], true);
    }

    private function assertAuditExists(
        string $action,
        int $entityId
    ): void {
        $audit = db_connect()
            ->table('audit_logs')
            ->where('action', $action)
            ->where('entity_type', 'user')
            ->where('entity_id', $entityId)
            ->get()
            ->getRowArray();

        $this->assertNotNull(
            $audit,
            "Expected audit entry '{$action}' was not found."
        );

        $this->assertSame(
            $this->actorId,
            (int) $audit['actor_user_id']
        );
    }
}