<?php

namespace Tests\App\Services;

use App\Models\UserModel;
use App\Services\AuditLogService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class AuditLogServiceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private int $actorId;

    protected function setUp(): void
    {
        parent::setUp();

        $userModel = new UserModel();

        $this->actorId = (int) $userModel->insert([
            'name' => 'Audit Administrator',
            'email' => 'audit-admin@test.local',
            'password_hash' => password_hash(
                'AuditPassword123!',
                PASSWORD_DEFAULT
            ),
            'status' => 'active',
        ], true);
    }

    public function testAuditEntryCanBeRecorded(): void
    {
        $service = new AuditLogService();

        $id = $service->record(
            actorUserId: $this->actorId,
            action: 'user.created',
            entityType: 'user',
            entityId: 100,
            newValues: [
                'name' => 'Test User',
                'status' => 'active',
            ],
            metadata: [
                'source' => 'admin-api',
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
            ]
        );

        $this->assertGreaterThan(0, $id);

        $audit = db_connect()
            ->table('audit_logs')
            ->where('id', $id)
            ->get()
            ->getRowArray();

        $this->assertNotNull($audit);
        $this->assertSame('user.created', $audit['action']);
        $this->assertSame('user', $audit['entity_type']);
        $this->assertSame($this->actorId, (int) $audit['actor_user_id']);
        $this->assertSame('127.0.0.1', $audit['ip_address']);
        $this->assertSame('PHPUnit', $audit['user_agent']);

        $newValues = json_decode($audit['new_values'], true);

        $this->assertSame('Test User', $newValues['name']);
    }

    public function testAuditActionIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new AuditLogService())->record(
            actorUserId: $this->actorId,
            action: '',
            entityType: 'user'
        );
    }
}