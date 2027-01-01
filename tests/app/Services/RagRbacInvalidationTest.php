<?php

namespace Tests\App\Services;

use App\Models\RolePermissionModel;
use App\Models\UserRoleModel;
use App\Services\UserManagementService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class RagRbacInvalidationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

    private UserRoleModel $userRoleModel;
    private RolePermissionModel $rolePermissionModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userRoleModel = new UserRoleModel();
        $this->rolePermissionModel = new RolePermissionModel();
    }

    public function testRoleAssignmentAndRemovalInvalidateAuthorization(): void
    {
        $userId = $this->createUser('rag-invalidation-role@example.invalid');
        $roleId = $this->createRole('rag-invalidation-role');

        $this->assertTrue(
            $this->userRoleModel->assignRole($userId, $roleId)
        );
        $this->assertSame(1, $this->tokenVersion($userId));

        $this->assertTrue(
            $this->userRoleModel->removeRole($userId, $roleId)
        );
        $this->assertSame(2, $this->tokenVersion($userId));

        $this->assertTrue(
            $this->userRoleModel->removeRole($userId, $roleId)
        );
        $this->assertSame(2, $this->tokenVersion($userId));
    }

    public function testPermissionAssignmentAndRemovalInvalidateAuthorization(): void
    {
        $userId = $this->createUser('rag-invalidation-permission@example.invalid');
        $roleId = $this->createRole('rag-invalidation-permission-role');
        $permissionId = $this->createPermission(
            'rag-invalidation.permission',
            'RAG Invalidation Test'
        );

        $this->db->table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->delete();

        $existing = $this->db->table('user_roles')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->get()
            ->getRowArray();
        if ($existing === null) {
            $existing = $this->db->table('user_roles')
                ->where('user_id', $userId)
                ->where('role_id', $roleId)
                ->get()
                ->getRowArray();
            if ($existing === null) {
                $this->db->table('user_roles')->insert([
                    'user_id' => $userId,
                    'role_id' => $roleId,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                $this->db->table('users')
                    ->where('id', $userId)
                    ->update(['token_version' => 0]);
            }
        }

        $this->assertTrue(
            $this->rolePermissionModel->assignPermission(
                $roleId,
                $permissionId
            )
        );
        $this->assertSame(1, $this->tokenVersion($userId));

        $this->assertTrue(
            $this->rolePermissionModel->removePermission(
                $roleId,
                $permissionId
            )
        );
        $this->assertSame(2, $this->tokenVersion($userId));
    }

    public function testNoOpRoleReplacementDoesNotInvalidateAuthorization(): void
    {
        $userId = $this->createUser('rag-invalidation-noop@example.invalid');
        $roleId = $this->createRole('doctor');

        $this->db->table('user_roles')->insert([
            'user_id' => $userId,
            'role_id' => $roleId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $service = new UserManagementService();
        $actorId = $this->createUser('rag-invalidation-actor@example.invalid');

        $service->assignRoles(
            $userId,
            ['doctor'],
            $actorId
        );

        $this->assertSame(0, $this->tokenVersion($userId));
    }

    private function createUser(string $email): int
    {
        $existing = $this->db->table('users')
            ->where('email', $email)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            $userId = (int) $existing['id'];
            $this->db->table('user_roles')
                ->where('user_id', $userId)
                ->delete();
            $this->db->table('users')
                ->where('id', $userId)
                ->update([
                    'token_version' => 0,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            return $userId;
        }

        $this->db->table('users')->insert([
            'name' => 'RAG Invalidation Test',
            'email' => $email,
            'password_hash' => password_hash('Password123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ]);

        return (int) $this->db->insertID();
    }

    private function createRole(string $slug): int
    {
        $role = $this->db->table('roles')
            ->where('slug', $slug)
            ->get()
            ->getRowArray();

        if ($role !== null) {
            return (int) $role['id'];
        }

        $this->db->table('roles')->insert([
            'name' => ucfirst($slug),
            'slug' => $slug,
        ]);

        return (int) $this->db->insertID();
    }

    private function createPermission(
        string $slug,
        string $name
    ): int {
        $permission = $this->db->table('permissions')
            ->where('slug', $slug)
            ->get()
            ->getRowArray();

        if ($permission !== null) {
            return (int) $permission['id'];
        }

        $this->db->table('permissions')->insert([
            'name' => $name,
            'slug' => $slug,
            'module' => 'test',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function tokenVersion(int $userId): int
    {
        $user = $this->db->table('users')
            ->select('token_version')
            ->where('id', $userId)
            ->get()
            ->getRowArray();

        return (int) ($user['token_version'] ?? 0);
    }
}
