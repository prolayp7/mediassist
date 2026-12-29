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

    public function testListLogsReturnsPagination(): void
{
    $service = new AuditLogService();

    $service->record(
        actorUserId: $this->actorId,
        action: 'user.created',
        entityType: 'user',
        entityId: 101,
        newValues: ['name' => 'User One']
    );

    $service->record(
        actorUserId: $this->actorId,
        action: 'user.updated',
        entityType: 'user',
        entityId: 102,
        newValues: ['name' => 'User Two']
    );

    $result = $service->listLogs([
        'page' => 1,
        'per_page' => 1,
    ]);

    $this->assertCount(1, $result['items']);
    $this->assertSame(1, $result['pagination']['page']);
    $this->assertSame(1, $result['pagination']['per_page']);
    $this->assertSame(2, $result['pagination']['total']);
    $this->assertSame(2, $result['pagination']['total_pages']);
}

    public function testListLogsCanFilterByAction(): void
    {
        $service = new AuditLogService();

        $service->record(
            actorUserId: $this->actorId,
            action: 'user.created',
            entityType: 'user',
            entityId: 101
        );

        $service->record(
            actorUserId: $this->actorId,
            action: 'user.updated',
            entityType: 'user',
            entityId: 102
        );

        $result = $service->listLogs([
            'action' => 'user.created',
        ]);

        $this->assertCount(1, $result['items']);
        $this->assertSame('user.created', $result['items'][0]['action']);
    }

    public function testListLogsCanFilterByActor(): void
    {
        $service = new AuditLogService();

        $service->record(
            actorUserId: $this->actorId,
            action: 'user.created',
            entityType: 'user',
            entityId: 101
        );

        $result = $service->listLogs([
            'actor_user_id' => $this->actorId,
        ]);

        $this->assertCount(1, $result['items']);
        $this->assertSame(
            $this->actorId,
            (int) $result['items'][0]['actor_user_id']
        );
    }

    public function testListLogsCanFilterByEntity(): void
    {
        $service = new AuditLogService();

        $service->record(
            actorUserId: $this->actorId,
            action: 'user.updated',
            entityType: 'user',
            entityId: 101
        );

        $service->record(
            actorUserId: $this->actorId,
            action: 'user.updated',
            entityType: 'role',
            entityId: 101
        );

        $result = $service->listLogs([
            'entity_type' => 'user',
            'entity_id' => 101,
        ]);

        $this->assertCount(1, $result['items']);
        $this->assertSame('user', $result['items'][0]['entity_type']);
    }

    public function testListLogsRejectsInvalidDate(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new AuditLogService())->listLogs([
            'date_from' => 'not-a-date',
        ]);
    }

    public function testListLogsRejectsReversedDateRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new AuditLogService())->listLogs([
            'date_from' => '2026-12-29',
            'date_to' => '2026-12-01',
        ]);
    }

    public function testAuditLogDoesNotStoreSensitiveValues(): void
    {
        $service = new AuditLogService();

        $id = $service->record(
            actorUserId: $this->actorId,
            action: 'user.created',
            entityType: 'user',
            entityId: 101,
            newValues: [
                'name' => 'Test User',
                'password' => 'SecretPassword123!',
                'password_hash' => 'some-hash',
                'access_token' => 'secret-token',
            ]
        );

        $result = $service->listLogs([
            'entity_id' => 101,
        ]);

        $this->assertNotEmpty($result['items']);

        $newValues = $result['items'][0]['new_values'];

        $this->assertSame('Test User', $newValues['name']);
        $this->assertArrayNotHasKey('password', $newValues);
        $this->assertArrayNotHasKey('password_hash', $newValues);
        $this->assertArrayNotHasKey('access_token', $newValues);
    }
}