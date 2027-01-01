<?php

namespace Tests\App\Database;

require_once __DIR__ . '/../../../app/Database/Migrations/2027-01-01-180000_AddRagKnowledgePermissions.php';

use App\Database\Migrations\AddRagKnowledgePermissions;
use App\Database\Seeds\PermissionSeeder;
use App\Database\Seeds\RolePermissionSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class RagKnowledgePermissionMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = false;
    protected $namespace = 'App';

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
    }

    public function testMigrationRemediatesExistingIncorrectAssignment(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createPermissions();

        $this->db->table('role_permissions')->ignore(true)->insert([
            'role_id' => $roleIds['admin'],
            'permission_id' => $permissionIds['knowledge.manage'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('role_permissions')->ignore(true)->insert([
            'role_id' => $roleIds['admin'],
            'permission_id' => $permissionIds['unrelated.manage'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('role_permissions')->ignore(true)->insert([
            'role_id' => $roleIds['admin'],
            'permission_id' => $permissionIds['unrelated.manage'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('role_permissions')->ignore(true)->insert([
            'role_id' => $roleIds['patient'],
            'permission_id' => $permissionIds['knowledge.query.staff'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $migration = new AddRagKnowledgePermissions();
        $migration->up();
        $migration->up();

        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['knowledge.manage'],
            0
        );
        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['knowledge.query'],
            1
        );
        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['knowledge.query.staff'],
            1
        );
        $this->assertAssignmentCount(
            $roleIds['patient'],
            $permissionIds['knowledge.query'],
            1
        );
        $this->assertAssignmentCount(
            $roleIds['patient'],
            $permissionIds['knowledge.query.staff'],
            0
        );
        $this->assertAssignmentCount(
            $roleIds['doctor'],
            $permissionIds['knowledge.query.staff'],
            1
        );
        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['unrelated.manage'],
            1
        );
    }

    public function testReRunningSeedersDoesNotRestoreAdminManagementGrant(): void
    {
        $roleIds = $this->createRoles();
        $permissionSeeder = new PermissionSeeder(
            config('Database'),
            $this->db
        );
        $permissionSeeder->run();
        $rolePermissionSeeder = new RolePermissionSeeder(
            config('Database'),
            $this->db
        );
        $rolePermissionSeeder->run();
        $rolePermissionSeeder->run();

        $managePermission = $this->db->table('permissions')
            ->where('slug', 'knowledge.manage')
            ->get()
            ->getRowArray();

        $this->assertNotNull($managePermission);

        $this->assertAssignmentCount(
            $roleIds['admin'],
            (int) $managePermission['id'],
            0
        );
        $this->assertAssignmentCount(
            $roleIds['admin'],
            $this->permissionId('knowledge.query'),
            1
        );
        $this->assertAssignmentCount(
            $roleIds['admin'],
            $this->permissionId('knowledge.query.staff'),
            1
        );
        $this->assertAssignmentCount(
            $roleIds['patient'],
            $this->permissionId('knowledge.query.staff'),
            0
        );
    }

    public function testRollbackPreservesPreexistingPermissionsAndAssignments(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createPermissions();

        $this->db->table('role_permissions')->ignore(true)->insert([
            'role_id' => $roleIds['admin'],
            'permission_id' => $permissionIds['knowledge.manage'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->db->table('role_permissions')->ignore(true)->insert([
            'role_id' => $roleIds['admin'],
            'permission_id' => $permissionIds['unrelated.manage'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $migration = new AddRagKnowledgePermissions();
        $migration->up();
        $migration->down();

        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['knowledge.manage'],
            1
        );
        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['unrelated.manage'],
            1
        );

        $this->assertSame(
            1,
            $this->db->table('permissions')
                ->where('slug', 'knowledge.manage')
                ->countAllResults()
        );
    }

    public function testRollbackDoesNotReintroduceAdminManagementGrant(): void
    {
        $roleIds = $this->createRoles();
        $permissionIds = $this->createPermissions();

        $migration = new AddRagKnowledgePermissions();
        $migration->up();
        $migration->down();

        $this->assertAssignmentCount(
            $roleIds['admin'],
            $permissionIds['knowledge.manage'],
            0
        );

        $this->assertSame(
            3,
            $this->db->table('permissions')
                ->whereIn('slug', [
                    'knowledge.manage',
                    'knowledge.query',
                    'knowledge.query.staff',
                ])
                ->countAllResults()
        );
    }

    private function createRoles(): array
    {
        $ids = [];

        foreach (
            ['super-admin', 'admin', 'doctor', 'patient']
            as $slug
        ) {
            $existing = $this->db->table('roles')
                ->where('slug', $slug)
                ->get()
                ->getRowArray();

            if ($existing !== null) {
                $ids[$slug] = (int) $existing['id'];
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

    private function createPermissions(): array
    {
        $definitions = [
            'knowledge.manage' => 'Manage Knowledge Base',
            'knowledge.query' => 'Query Knowledge Base',
            'knowledge.query.staff' => 'Query Staff Knowledge Base',
            'unrelated.manage' => 'Unrelated Manage Permission',
        ];

        $ids = [];

        foreach ($definitions as $slug => $name) {
            $existing = $this->db->table('permissions')
                ->where('slug', $slug)
                ->get()
                ->getRowArray();

            if ($existing !== null) {
                $ids[$slug] = (int) $existing['id'];
                continue;
            }

            $this->db->table('permissions')->insert([
                'name' => $name,
                'slug' => $slug,
                'module' => str_starts_with($slug, 'knowledge.')
                    ? 'knowledge'
                    : 'test',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $ids[$slug] = (int) $this->db->insertID();
        }

        return $ids;
    }

    private function permissionId(string $slug): int
    {
        $permission = $this->db->table('permissions')
            ->where('slug', $slug)
            ->get()
            ->getRowArray();

        if ($permission === null) {
            $this->fail("Permission {$slug} was not created.");
        }

        return (int) $permission['id'];
    }

    private function assertAssignmentCount(
        int $roleId,
        int $permissionId,
        int $expected
    ): void {
        $this->assertSame(
            $expected,
            $this->db->table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->countAllResults()
        );
    }
}
