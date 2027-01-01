<?php

namespace Tests\App\Services;

use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Services\AuthorizationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use InvalidArgumentException;

/**
 * @internal
 */
final class AuthorizationServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private AuthorizationService $authorizationService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authorizationService = new AuthorizationService(
            new RoleModel(),
            new PermissionModel()
        );
    }

    /**
     * Create a test user.
     */
    private function createUser(
        string $email = 'patient@example.com'
    ): int {
        $this->db->table('users')->insert([
            'name' => 'Test User',
            'email' => $email,
            'password_hash' => password_hash(
                'Password123!',
                PASSWORD_DEFAULT
            ),
            'status' => 'active',
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Create a role.
     */
    private function createRole(
        string $slug,
        string $name
    ): int {
        $this->db->table('roles')->insert([
            'name' => $name,
            'slug' => $slug,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Create a permission.
     */
    private function createPermission(
        string $slug,
        string $name,
        string $module
    ): int {
        $existing = $this->db->table('permissions')
            ->where('slug', $slug)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $this->db->table('permissions')->insert([
            'name' => $name,
            'slug' => $slug,
            'module' => $module,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Assign a role to a user.
     */
    private function assignRole(
        int $userId,
        int $roleId
    ): void {
        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
        ]);
    }

    /**
     * Assign a permission to a role.
     */
    private function assignPermission(
        int $roleId,
        int $permissionId
    ): void {
        $this->db->table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
        ]);
    }

    public function testGetUserRolesReturnsAssignedRoles(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $this->assignRole($userId, $roleId);

        $roles = $this->authorizationService
            ->getUserRoles($userId);

        $this->assertContains('patient', $roles);
    }

    public function testHasRoleReturnsTrueForAssignedRole(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('doctor', 'Doctor');

        $this->assignRole($userId, $roleId);

        $this->assertTrue(
            $this->authorizationService->hasRole(
                $userId,
                'doctor'
            )
        );
    }

    public function testHasRoleReturnsFalseForUnassignedRole(): void
    {
        $userId = $this->createUser();

        $this->assertFalse(
            $this->authorizationService->hasRole(
                $userId,
                'doctor'
            )
        );
    }

    public function testHasAnyRoleReturnsTrueWhenOneRoleMatches(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $this->assignRole($userId, $roleId);

        $this->assertTrue(
            $this->authorizationService->hasAnyRole(
                $userId,
                ['doctor', 'patient']
            )
        );
    }

    public function testHasPermissionReturnsTrueForAssignedPermission(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $permissionId = $this->createPermission(
            'appointments.create',
            'Create Appointment',
            'appointments'
        );

        $this->assignRole($userId, $roleId);
        $this->assignPermission($roleId, $permissionId);

        $this->assertTrue(
            $this->authorizationService->hasPermission(
                $userId,
                'appointments.create'
            )
        );
    }

    public function testHasPermissionReturnsFalseForUnassignedPermission(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $this->assignRole($userId, $roleId);

        $this->assertFalse(
            $this->authorizationService->hasPermission(
                $userId,
                'consultations.manage'
            )
        );
    }

    public function testSuperAdminHasAllPermissions(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole(
            'super-admin',
            'Super Administrator'
        );

        $this->assignRole($userId, $roleId);

        $this->assertTrue(
            $this->authorizationService->hasPermission(
                $userId,
                'any.permission'
            )
        );
    }

    public function testHasAnyPermissionReturnsTrueWhenOneMatches(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $permissionId = $this->createPermission(
            'doctors.view',
            'View Doctors',
            'doctors'
        );

        $this->assignRole($userId, $roleId);
        $this->assignPermission($roleId, $permissionId);

        $this->assertTrue(
            $this->authorizationService->hasAnyPermission(
                $userId,
                ['doctors.view', 'patients.manage']
            )
        );
    }

    public function testHasAllPermissionsReturnsTrueWhenAllMatch(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $permissionOne = $this->createPermission(
            'doctors.view',
            'View Doctors',
            'doctors'
        );

        $permissionTwo = $this->createPermission(
            'appointments.view',
            'View Appointments',
            'appointments'
        );

        $this->assignRole($userId, $roleId);
        $this->assignPermission($roleId, $permissionOne);
        $this->assignPermission($roleId, $permissionTwo);

        $this->assertTrue(
            $this->authorizationService->hasAllPermissions(
                $userId,
                ['doctors.view', 'appointments.view']
            )
        );
    }

    public function testHasAllPermissionsReturnsFalseWhenOneIsMissing(): void
    {
        $userId = $this->createUser();

        $roleId = $this->createRole('patient', 'Patient');

        $permissionId = $this->createPermission(
            'doctors.view',
            'View Doctors',
            'doctors'
        );

        $this->assignRole($userId, $roleId);
        $this->assignPermission($roleId, $permissionId);

        $this->assertFalse(
            $this->authorizationService->hasAllPermissions(
                $userId,
                ['doctors.view', 'patients.manage']
            )
        );
    }

    public function testEmptyPermissionListReturnsFalse(): void
    {
        $userId = $this->createUser();

        $this->assertFalse(
            $this->authorizationService->hasAnyPermission(
                $userId,
                []
            )
        );

        $this->assertFalse(
            $this->authorizationService->hasAllPermissions(
                $userId,
                []
            )
        );
    }

    public function testInvalidUserIdThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->authorizationService->getUserRoles(0);
    }
}