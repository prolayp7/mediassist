<?php

namespace Tests\App\Services;

use App\Exceptions\AuthorizationException;
use App\Models\PermissionModel;
use App\Models\RoleModel;
use App\Models\UserRoleModel;
use App\Services\AuthorizationService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class RagAuthorizationServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private AuthorizationService $authorizationService;

    protected function setUp(): void
    {
        parent::setUp();

        $permissionIds = [];
        foreach (
            [
                'knowledge.manage',
                'knowledge.query',
                'knowledge.query.staff',
            ] as $slug
        ) {
            $permission = $this->db->table('permissions')
                ->where('slug', $slug)
                ->get()
                ->getRowArray();
            if ($permission !== null) {
                $permissionIds[] = (int) $permission['id'];
            }
        }
        if ($permissionIds !== []) {
            $this->db->table('role_permissions')
                ->whereIn('permission_id', $permissionIds)
                ->delete();
        }

        foreach (
            [
                'rag-super@example.invalid',
                'rag-admin@example.invalid',
                'rag-doctor@example.invalid',
                'rag-patient@example.invalid',
                'rag-admin-only@example.invalid',
                'rag-doctor-staff-missing@example.invalid',
                'rag-admin-with-manage@example.invalid',
                'rag-super-removal@example.invalid',
                'rag-doctor-with-manage@example.invalid',
                'rag-patient-with-manage@example.invalid',
            ] as $email
        ) {
            $this->db->table('users')
                ->where('email', $email)
                ->delete();
        }

        $this->authorizationService = new AuthorizationService(
            new RoleModel(),
            new PermissionModel()
        );
    }

    public function testKnowledgePermissionMatrix(): void
    {
        $permissionIds = $this->createKnowledgePermissions();
        $roleIds = $this->createRoles();

        $superAdminUser = $this->createUser('rag-super@example.invalid');
        $adminUser = $this->createUser('rag-admin@example.invalid');
        $doctorUser = $this->createUser('rag-doctor@example.invalid');
        $patientUser = $this->createUser('rag-patient@example.invalid');

        $this->assignRole($superAdminUser, $roleIds['super-admin']);
        $this->assignRole($adminUser, $roleIds['admin']);
        $this->assignRole($doctorUser, $roleIds['doctor']);
        $this->assignRole($patientUser, $roleIds['patient']);

        $this->assignPermission($adminUser, $roleIds['admin'], $permissionIds['knowledge.query']);
        $this->assignPermission($adminUser, $roleIds['admin'], $permissionIds['knowledge.query.staff']);
        $this->assignPermission($doctorUser, $roleIds['doctor'], $permissionIds['knowledge.query']);
        $this->assignPermission($doctorUser, $roleIds['doctor'], $permissionIds['knowledge.query.staff']);
        $this->assignPermission($patientUser, $roleIds['patient'], $permissionIds['knowledge.query']);

        $this->assertSame(
            1,
            $this->db->table('role_permissions')
                ->where('role_id', $roleIds['patient'])
                ->where('permission_id', $permissionIds['knowledge.query'])
                ->countAllResults()
        );
        $this->assertSame(
            0,
            $this->db->table('role_permissions')
                ->where('role_id', $roleIds['patient'])
                ->where('permission_id', $permissionIds['knowledge.query.staff'])
                ->countAllResults()
        );

        $this->assertTrue($this->authorizationService->isSuperAdmin($superAdminUser));
        $this->authorizationService->requireSuperAdmin($superAdminUser);
        $this->assertFalse($this->authorizationService->isSuperAdmin($adminUser));

        $this->assertTrue($this->authorizationService->canQueryKnowledge($superAdminUser));
        $this->assertTrue($this->authorizationService->canQueryStaffKnowledge($superAdminUser));
        $this->assertTrue($this->authorizationService->canQueryKnowledge($adminUser));
        $this->assertTrue($this->authorizationService->canQueryStaffKnowledge($adminUser));
        $this->assertTrue($this->authorizationService->canQueryKnowledge($doctorUser));
        $this->assertTrue($this->authorizationService->canQueryStaffKnowledge($doctorUser));
        $this->assertTrue($this->authorizationService->canQueryKnowledge($patientUser));
        $this->assertFalse($this->authorizationService->canQueryStaffKnowledge($patientUser));
    }

    public function testAdminWithKnowledgeManageCannotRequireSuperAdmin(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createKnowledgePermissions();
        $adminUser = $this->createUser('rag-admin-with-manage@example.invalid');
        $this->assignRole($adminUser, $roleIds['admin']);
        $this->assignPermission(
            $adminUser,
            $roleIds['admin'],
            $permissionIds['knowledge.manage']
        );

        $this->expectException(AuthorizationException::class);
        $this->authorizationService->requireSuperAdmin($adminUser);
    }

    public function testSuperAdminRoleRemovalRevokesRequireSuperAdmin(): void
    {
        $roleIds = $this->createRoles();
        $superAdminUser = $this->createUser('rag-super-removal@example.invalid');
        $this->assignRole($superAdminUser, $roleIds['super-admin']);

        $this->assertTrue(
            $this->authorizationService->isSuperAdmin($superAdminUser)
        );

        $userRoleModel = new UserRoleModel();
        $this->assertTrue(
            $userRoleModel->removeRole(
                $superAdminUser,
                $roleIds['super-admin']
            )
        );

        $this->assertFalse(
            $this->authorizationService->isSuperAdmin($superAdminUser)
        );
    }

    public function testDoctorWithKnowledgeManageCannotRequireSuperAdmin(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createKnowledgePermissions();
        $doctorUser = $this->createUser('rag-doctor-with-manage@example.invalid');
        $this->assignRole($doctorUser, $roleIds['doctor']);
        $this->assignPermission(
            $doctorUser,
            $roleIds['doctor'],
            $permissionIds['knowledge.manage']
        );

        $this->expectException(AuthorizationException::class);
        $this->authorizationService->requireSuperAdmin($doctorUser);
    }

    public function testPatientWithKnowledgeManageCannotRequireSuperAdmin(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createKnowledgePermissions();
        $patientUser = $this->createUser('rag-patient-with-manage@example.invalid');
        $this->assignRole($patientUser, $roleIds['patient']);
        $this->assignPermission(
            $patientUser,
            $roleIds['patient'],
            $permissionIds['knowledge.manage']
        );

        $this->expectException(AuthorizationException::class);
        $this->authorizationService->requireSuperAdmin($patientUser);
    }

    public function testRequireSuperAdminRejectsAdmin(): void
    {
        $roleIds = $this->createRoles();
        $adminUser = $this->createUser('rag-admin-only@example.invalid');
        $this->assignRole($adminUser, $roleIds['admin']);

        $this->expectException(AuthorizationException::class);
        $this->authorizationService->requireSuperAdmin($adminUser);
    }

    public function testStaffQueryRequiresGeneralAndStaffPermissions(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createKnowledgePermissions();
        $doctorUser = $this->createUser('rag-doctor-staff-missing@example.invalid');
        $this->assignRole($doctorUser, $roleIds['doctor']);
        $this->assignPermission($doctorUser, $roleIds['doctor'], $permissionIds['knowledge.query.staff']);

        $this->assertFalse(
            $this->authorizationService->canQueryStaffKnowledge($doctorUser)
        );
    }

    private function createRoles(): array
    {
        $ids = [];

        foreach (['super-admin', 'admin', 'doctor', 'patient'] as $slug) {
            $role = $this->db->table('roles')
                ->where('slug', $slug)
                ->get()
                ->getRowArray();

            if ($role !== null) {
                $ids[$slug] = (int) $role['id'];
                continue;
            }

            $this->db->table('roles')->insert([
                'name' => ucfirst($slug),
                'slug' => $slug,
            ]);
            $ids[$slug] = (int) $this->db->insertID();
        }

        return $ids;
    }

    private function createKnowledgePermissions(): array
    {
        $ids = [];

        foreach (
            [
                'knowledge.manage',
                'knowledge.query',
                'knowledge.query.staff',
            ] as $slug
        ) {
            $permission = $this->db->table('permissions')
                ->where('slug', $slug)
                ->get()
                ->getRowArray();

            if ($permission !== null) {
                $ids[$slug] = (int) $permission['id'];
                continue;
            }

            $this->db->table('permissions')->insert([
                'name' => $slug,
                'slug' => $slug,
                'module' => 'knowledge',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $permission = $this->db->table('permissions')
                ->where('slug', $slug)
                ->get()
                ->getRowArray();

            if ($permission === null) {
                throw new \RuntimeException(
                    "Unable to create test permission {$slug}."
                );
            }

            $ids[$slug] = (int) $permission['id'];
        }

        return $ids;
    }

    private function createUser(string $email): int
    {
        $this->db->table('users')->insert([
            'name' => 'RAG Test User',
            'email' => $email,
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);

        return (int) $this->db->insertID();
    }

    private function assignRole(int $userId, int $roleId): void
    {
        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function assignPermission(
        int $userId,
        int $roleId,
        int $permissionId
    ): void {
        $existing = $this->db->table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return;
        }

        $this->db->table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
