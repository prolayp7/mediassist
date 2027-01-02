<?php

namespace Tests\App\Services\Agent;

use App\Models\AgentActionOperationModel;
use App\Models\AgentPendingActionModel;
use App\Services\Agent\AgentConversationService;
use App\Services\Agent\AgentPendingActionService;
use App\Services\AppointmentService;
use App\Services\AuditLogService;
use App\Services\AuthorizationService;
use App\Services\ConsultationCancellationService;
use App\Services\SlotHoldService;
use CodeIgniter\Cache\Handlers\FileHandler;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Cache;
use DomainException;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class AgentPendingActionInnoDbConcurrencyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private array $userIds = [];
    private array $actionIds = [];
    private array $conversationIds = [];
    private array $appointmentIds = [];
    private array $availabilitySlotIds = [];
    private array $createdRoleIds = [];
    private array $createdPermissionIds = [];
    private array $createdRolePermissionIds = [];

    protected function setUp(): void
    {
        $guard = Database::connect('tests', false);
        $meta = $guard->query(
            'SELECT DATABASE() AS db_name, @@default_storage_engine AS storage_engine'
        )->getRowArray();
        $guard->close();

        if (
            ($meta['db_name'] ?? null) !== 'mediassist_test'
            || ($meta['storage_engine'] ?? null) !== 'InnoDB'
        ) {
            throw new RuntimeException(
                'Refusing migration refresh outside mediassist_test/InnoDB.'
            );
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->actionIds as $actionId) {
            $this->db->table('agent_pending_actions')
                ->where('id', $actionId)
                ->delete();
        }

        foreach ($this->userIds as $userId) {
            $this->db->table('audit_logs')
                ->where('actor_user_id', $userId)
                ->delete();
        }

        foreach ($this->appointmentIds as $appointmentId) {
            $this->db->table('appointments')
                ->where('id', $appointmentId)
                ->delete();
        }

        foreach ($this->availabilitySlotIds as $slotId) {
            $this->db->table('availability_slots')
                ->where('id', $slotId)
                ->delete();
        }

        foreach ($this->userIds as $userId) {
            $this->db->table('users')->where('id', $userId)->delete();
        }

        foreach ($this->conversationIds as [$conversationId, $userId]) {
            $this->conversationService()->delete(
                $conversationId,
                $userId
            );
        }

        foreach ($this->userIds as $userId) {
            $this->db->table('user_roles')
                ->where('user_id', $userId)
                ->delete();
        }

        foreach ($this->createdRolePermissionIds as $id) {
            $this->db->table('role_permissions')->where('id', $id)->delete();
        }
        foreach ($this->createdRoleIds as $id) {
            $this->db->table('roles')->where('id', $id)->delete();
        }
        foreach ($this->createdPermissionIds as $id) {
            $this->db->table('permissions')->where('id', $id)->delete();
        }

        parent::tearDown();
    }

    public function testConcurrentApprovalsProduceOneTransitionAndOneOperation(): void
    {
        [$userId, $conversationId] = $this->createAuthorizedContext();
        $authorization = new AuthorizationService(null, null, $this->db);
        $this->assertTrue($authorization->hasRole($userId, 'patient'));
        $this->assertTrue(
            $authorization->hasPermission($userId, 'appointments.create')
        );
        $this->assertTrue(
            $this->conversationService()->owns(
                $conversationId,
                $userId
            )
        );
        $actionId = $this->createAction(
            $userId,
            $conversationId,
            AgentPendingActionModel::PENDING_APPROVAL
        );

        [$waiters, $results] = $this->runCompetingCalls(
            $actionId,
            'approve',
            [$userId, $actionId]
        );

        $this->assertSame(2, $waiters);
        $this->assertCount(2, $results);
        $this->assertCount(
            2,
            array_filter(
                $results,
                static fn (array $result): bool => $result['ok'] ?? false
            )
        );
        $this->assertCount(
            1,
            array_filter(
                $results,
                static fn (array $result): bool =>
                    ($result['ok'] ?? false)
                    && ($result['execution_status'] ?? null) === 'failed'
            ),
            json_encode($results, JSON_UNESCAPED_SLASHES)
        );
        $this->assertSame(
            AgentPendingActionModel::FAILED,
            $this->action($actionId)['status']
        );
        $this->assertSame(
            1,
            $this->db->table('agent_action_operations')
                ->where('pending_action_id', $actionId)
                ->countAllResults()
        );
        $this->assertSame(
            1,
            $this->db->table('audit_logs')
                ->where('entity_type', 'agent_pending_action')
                ->where('entity_id', $actionId)
                ->where('action', 'agent.pending_action.approved')
                ->countAllResults()
        );
    }

    public function testConcurrentExecutionClaimsCreateOneOperationRecord(): void
    {
        [$userId, $conversationId] = $this->createAuthorizedContext();
        $actionId = $this->createAction(
            $userId,
            $conversationId,
            AgentPendingActionModel::APPROVED
        );
        $approvedRow = $this->action($actionId);

        [$waiters, $results] = $this->runCompetingCalls(
            $actionId,
            'claimApprovedAction',
            [$userId, $approvedRow]
        );

        $this->assertSame(2, $waiters);
        $this->assertCount(2, $results);
        $this->assertCount(
            2,
            array_filter(
                $results,
                static fn (array $result): bool => $result['ok'] ?? false
            )
        );
        $this->assertCount(
            1,
            array_filter(
                $results,
                static fn (array $result): bool =>
                    ($result['ok'] ?? false)
                    && ($result['returned_array'] ?? false)
            ),
            json_encode($results, JSON_UNESCAPED_SLASHES)
        );
        $this->assertSame(
            AgentPendingActionModel::EXECUTING,
            $this->action($actionId)['status']
        );
        $operation = $this->db->table('agent_action_operations')
            ->where('pending_action_id', $actionId)
            ->get()
            ->getRowArray();
        $this->assertIsArray($operation);
        $this->assertSame('CLAIMED', $operation['status']);
        $this->assertSame(
            1,
            $this->db->table('agent_action_operations')
                ->where('pending_action_id', $actionId)
                ->countAllResults()
        );

        $duplicate = $this->invokePrivate(
            $this->newService($this->db),
            'claimApprovedAction',
            [$userId, $approvedRow]
        );
        $this->assertNull($duplicate);
    }

    public function testConcurrentRecoveryReconcilesOnceAndRejectsStaleFinalization(): void
    {
        [$userId, $conversationId] = $this->createAuthorizedContext();
        $leaseId = bin2hex(random_bytes(32));
        $actionId = $this->createAction(
            $userId,
            $conversationId,
            AgentPendingActionModel::EXECUTING,
            [
                'execution_lease_id' => $leaseId,
                'lease_expires_at' => gmdate(
                    'Y-m-d H:i:s',
                    time() - 30
                ),
                'executing_owner' => bin2hex(random_bytes(24)),
                'executed_at' => gmdate('Y-m-d H:i:s', time() - 330),
                'version' => 3,
            ]
        );
        $this->createOperation($actionId, 'DISPATCHING');

        [$waiters, $results] = $this->runCompetingCalls(
            $actionId,
            'recoverExpiredExecutionsForAction',
            [$actionId]
        );

        $this->assertSame(2, $waiters);
        $this->assertCount(2, $results);
        $this->assertCount(
            2,
            array_filter(
                $results,
                static fn (array $result): bool => $result['ok'] ?? false
            )
        );
        $this->assertCount(
            1,
            array_filter(
                $results,
                static fn (array $result): bool =>
                    ($result['ok'] ?? false)
                    && ($result['value'] ?? null)
                        === 'reconciliation_required'
            )
        );
        $this->assertSame(
            AgentPendingActionModel::REQUIRES_RECONCILIATION,
            $this->action($actionId)['status']
        );
        $this->assertSame(
            'RECONCILIATION_REQUIRED',
            $this->db->table('agent_action_operations')
                ->where('pending_action_id', $actionId)
                ->get()
                ->getRowArray()['status']
        );

        $staleFinalization = $this->invokePrivate(
            $this->newService($this->db),
            'completeExecution',
            [$actionId, $userId, $leaseId, 3]
        );
        $this->assertFalse($staleFinalization);
        $this->assertSame(
            AgentPendingActionModel::REQUIRES_RECONCILIATION,
            $this->action($actionId)['status']
        );
    }

    public function testChangedBookingAndCancellationFactsFailBeforeDispatch(): void
    {
        [$userId] = $this->createAuthorizedContext();
        $doctorUserId = $this->createUser();
        $this->db->table('doctor_profiles')->insert([
            'user_id' => $doctorUserId,
            'registration_number' => 'TEST-' . bin2hex(random_bytes(8)),
            'qualification' => 'Test qualification',
            'verification_status' => 'verified',
        ]);
        $doctorProfileId = (int) $this->db->insertID();
        $this->db->table('patient_profiles')->insert([
            'user_id' => $userId,
        ]);
        $patientProfileId = (int) $this->db->insertID();

        $startAt = gmdate('Y-m-d H:i:s', time() + 86400);
        $endAt = gmdate('Y-m-d H:i:s', time() + 88200);
        $this->db->table('availability_slots')->insert([
            'doctor_profile_id' => $doctorProfileId,
            'starts_at_utc' => $startAt,
            'ends_at_utc' => $endAt,
            'timezone' => 'UTC',
            'status' => 'booked',
        ]);
        $slotId = (int) $this->db->insertID();
        $this->availabilitySlotIds[] = $slotId;

        $bookingRow = [
            'action_type' => 'create_booking_request',
        ];
        $this->assertDomainException(
            fn () => $this->invokePrivate(
                $this->newService($this->db),
                'validateBusinessFacts',
                [
                    $userId,
                    $bookingRow,
                    [
                        'availability_slot_id' => $slotId,
                        'consultation_mode' => 'video',
                    ],
                ]
            )
        );

        $this->db->table('appointments')->insert([
            'appointment_number' => 'TEST-' . bin2hex(random_bytes(8)),
            'patient_profile_id' => $patientProfileId,
            'doctor_profile_id' => $doctorProfileId,
            'availability_slot_id' => $slotId,
            'scheduled_start_at' => $startAt,
            'scheduled_end_at' => $endAt,
            'timezone' => 'UTC',
            'status' => 'cancelled',
            'consultation_mode' => 'video',
            'created_by_user_id' => $userId,
        ]);
        $appointmentId = (int) $this->db->insertID();
        $this->appointmentIds[] = $appointmentId;

        $cancellationRow = [
            'action_type' => 'cancel_consultation',
        ];
        $this->assertDomainException(
            fn () => $this->invokePrivate(
                $this->newService($this->db),
                'validateBusinessFacts',
                [
                    $userId,
                    $cancellationRow,
                    [
                        'appointment_id' => $appointmentId,
                        'reason' => null,
                        'expected_status' => 'confirmed',
                        'expected_scheduled_start_at' => $startAt,
                        'expected_scheduled_end_at' => $endAt,
                        'expected_availability_slot_id' => $slotId,
                        'expected_consultation_mode' => 'video',
                    ],
                ]
            )
        );
    }

    private function createAuthorizedContext(): array
    {
        $userId = $this->createUser();
        $roleId = $this->ensureRow(
            'roles',
            ['slug' => 'patient'],
            ['name' => 'Patient', 'slug' => 'patient'],
            'roles'
        );
        $permissionId = $this->ensureRow(
            'permissions',
            ['slug' => 'appointments.create'],
            [
                'name' => 'Create Appointments',
                'slug' => 'appointments.create',
                'module' => 'appointments',
            ],
            'permissions'
        );
        $this->ensureRow(
            'user_roles',
            ['user_id' => $userId, 'role_id' => $roleId],
            ['user_id' => $userId, 'role_id' => $roleId]
        );
        $this->ensureRow(
            'role_permissions',
            ['role_id' => $roleId, 'permission_id' => $permissionId],
            ['role_id' => $roleId, 'permission_id' => $permissionId],
            'role_permissions'
        );

        $conversation = $this->conversationService()->create($userId);
        $this->conversationIds[] = [
            $conversation['conversation_id'],
            $userId,
        ];

        return [$userId, $conversation['conversation_id']];
    }

    private function createUser(): int
    {
        $this->db->table('users')->insert([
            'name' => 'Pending Action Concurrency Test',
            'email' => 'pending-action-' . bin2hex(random_bytes(8))
                . '@example.test',
            'password_hash' => password_hash(
                bin2hex(random_bytes(16)),
                PASSWORD_DEFAULT
            ),
            'status' => 'active',
        ]);
        $userId = (int) $this->db->insertID();
        $this->userIds[] = $userId;

        return $userId;
    }

    private function createAction(
        int $userId,
        string $conversationId,
        string $status,
        array $overrides = []
    ): int {
        $payload = [
            'availability_slot_id' => 999999999,
            'consultation_mode' => 'video',
        ];
        $serialized = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $now = gmdate('Y-m-d H:i:s');
        $approved = $status !== AgentPendingActionModel::PENDING_APPROVAL;
        $row = [
            'user_id' => $userId,
            'conversation_id' => $conversationId,
            'action_type' => 'create_booking_request',
            'target_entity_type' => 'availability_slot',
            'target_entity_id' => 999999999,
            'payload_json' => $serialized,
            'payload_hash' => hash('sha256', $serialized),
            'status' => $status,
            'idempotency_key' => 'test-' . bin2hex(random_bytes(24)),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 600),
            'approved_at' => $approved ? $now : null,
            'version' => $approved ? 2 : 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->db->table('agent_pending_actions')
            ->insert(array_replace($row, $overrides));
        $actionId = (int) $this->db->insertID();
        $this->actionIds[] = $actionId;

        return $actionId;
    }

    private function createOperation(int $actionId, string $status): void
    {
        $now = gmdate('Y-m-d H:i:s', time() - 330);
        $this->db->table('agent_action_operations')->insert([
            'pending_action_id' => $actionId,
            'operation_key' => 'create_booking_request:' . $actionId,
            'provider' => 'mediassist',
            'provider_idempotency_key' => 'test-' . bin2hex(random_bytes(24)),
            'request_payload_hash' => str_repeat('a', 64),
            'status' => $status,
            'attempt_count' => 1,
            'started_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function ensureRow(
        string $table,
        array $lookup,
        array $insert,
        ?string $trackCreated = null
    ): int {
        $builder = $this->db->table($table);
        foreach ($lookup as $column => $value) {
            $builder->where($column, $value);
        }
        $row = $builder->get()->getRowArray();
        if (is_array($row)) {
            return (int) $row['id'];
        }

        $this->db->table($table)->insert($insert);
        $id = (int) $this->db->insertID();
        if ($trackCreated === 'roles') {
            $this->createdRoleIds[] = $id;
        } elseif ($trackCreated === 'permissions') {
            $this->createdPermissionIds[] = $id;
        } elseif ($trackCreated === 'role_permissions') {
            $this->createdRolePermissionIds[] = $id;
        }

        return $id;
    }

    private function action(int $actionId): array
    {
        return $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->get()
            ->getRowArray();
    }

    private function newService(BaseConnection $db): AgentPendingActionService
    {
        $authorization = new AuthorizationService(null, null, $db);
        $audit = new AuditLogService(null, $db);
        $appointment = new AppointmentService(
            $db,
            authorizationService: $authorization,
            auditLogService: $audit
        );

        return new AgentPendingActionService(
            db: $db,
            actionModel: new AgentPendingActionModel($db),
            operationModel: new AgentActionOperationModel($db),
            conversationService: $this->conversationService(),
            authorizationService: $authorization,
            auditLogService: $audit,
            slotHoldService: new SlotHoldService(
                $db,
                authorizationService: $authorization,
                auditLogService: $audit
            ),
            cancellationService: new ConsultationCancellationService(
                $db,
                $appointment
            ),
            appointmentService: $appointment
        );
    }

    private function runCompetingCalls(
        int $actionId,
        string $methodName,
        array $arguments
    ): array {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped(
                'proc_open is required for independent MySQL worker processes.'
            );
        }

        $blocker = Database::connect('tests', false);
        $name = $blocker->query(
            'SELECT DATABASE() AS db_name'
        )->getRowArray()['db_name'] ?? null;
        if ($name !== 'mediassist_test') {
            $blocker->close();
            throw new RuntimeException(
                'Refusing concurrency workers outside mediassist_test.'
            );
        }

        $blocker->transBegin();
        $locked = $blocker->query(
            'SELECT id FROM agent_pending_actions WHERE id = ? FOR UPDATE',
            [$actionId]
        )->getRowArray();
        if (! is_array($locked)) {
            $blocker->transRollback();
            $blocker->close();
            throw new RuntimeException('Concurrency fixture was not found.');
        }

        $basePath = tempnam(sys_get_temp_dir(), 'mediassist-c2dt2-');
        if ($basePath === false) {
            $blocker->transRollback();
            $blocker->close();
            throw new RuntimeException('Unable to allocate worker barrier.');
        }
        unlink($basePath);

        $processes = [];
        $lockWaiters = 0;
        $released = false;

        try {
            for ($worker = 0; $worker < 2; $worker++) {
                $pipes = [];
                $process = proc_open(
                    [
                        PHP_BINARY,
                        ROOTPATH
                            . 'tests/_support/AgentPendingActionConcurrencyWorker.php',
                    ],
                    [
                        0 => ['pipe', 'r'],
                        1 => ['pipe', 'w'],
                        2 => ['pipe', 'w'],
                    ],
                    $pipes,
                    ROOTPATH
                );
                if (! is_resource($process)) {
                    throw new RuntimeException(
                        'Unable to start a DB worker process.'
                    );
                }
                fwrite($pipes[0], json_encode([
                    'base_path' => $basePath,
                    'worker' => $worker,
                    'method' => $methodName,
                    'arguments' => $arguments,
                ], JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                $processes[] = [$process, $pipes];
            }

            $connectionIds = [];
            $readyDeadline = microtime(true) + 10;
            while (count($connectionIds) < 2 && microtime(true) < $readyDeadline) {
                for ($worker = 0; $worker < 2; $worker++) {
                    $readyPath = $basePath . '.ready.' . $worker;
                    if (! isset($connectionIds[$worker]) && is_file($readyPath)) {
                        $ready = json_decode(
                            (string) file_get_contents($readyPath),
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );
                        $connectionIds[$worker] =
                            (int) $ready['connection_id'];
                    }
                }
                usleep(1_000);
            }
            if (count($connectionIds) !== 2) {
                throw new RuntimeException(
                    'DB workers did not reach the race barrier.'
                );
            }

            $waitDeadline = microtime(true) + 5;
            while (microtime(true) < $waitDeadline) {
                $placeholders = implode(
                    ',',
                    array_fill(0, count($connectionIds), '?')
                );
                $lockWaiters = (int) $this->db->query(
                    'SELECT COUNT(DISTINCT t.PROCESSLIST_ID) AS waiting
                     FROM performance_schema.data_lock_waits w
                     INNER JOIN performance_schema.threads t
                        ON t.THREAD_ID = w.REQUESTING_THREAD_ID
                     WHERE t.PROCESSLIST_ID IN (' . $placeholders . ')',
                    array_values($connectionIds)
                )->getRowArray()['waiting'];
                if ($lockWaiters === 2) {
                    break;
                }
                usleep(5_000);
            }

            $blocker->transCommit();
            $released = true;

            $results = [];
            foreach ($processes as [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $this->assertSame(
                    0,
                    $exitCode,
                    trim((string) $stderr . ' ' . (string) $stdout)
                );
            }

            for ($worker = 0; $worker < 2; $worker++) {
                $resultPath = $basePath . '.result.' . $worker;
                $this->assertFileExists($resultPath);
                $results[] = json_decode(
                    (string) file_get_contents($resultPath),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            }

            return [$lockWaiters, $results];
        } finally {
            if (! $released) {
                $blocker->transRollback();
            }
            $blocker->close();
            foreach ($processes as [$process, $pipes]) {
                foreach ([1, 2] as $pipeIndex) {
                    if (isset($pipes[$pipeIndex]) && is_resource($pipes[$pipeIndex])) {
                        fclose($pipes[$pipeIndex]);
                    }
                }
                if (is_resource($process)) {
                    proc_close($process);
                }
            }
            for ($worker = 0; $worker < 2; $worker++) {
                foreach (['ready', 'result'] as $suffix) {
                    $path = $basePath . '.' . $suffix . '.' . $worker;
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
    }

    private function invokePrivate(
        AgentPendingActionService $service,
        string $methodName,
        array $arguments
    ): mixed {
        return (new ReflectionMethod(
            AgentPendingActionService::class,
            $methodName
        ))->invokeArgs($service, $arguments);
    }

    private function conversationService(): AgentConversationService
    {
        return new AgentConversationService(
            new FileHandler(config(Cache::class))
        );
    }

    private function assertDomainException(callable $operation): void
    {
        try {
            $operation();
        } catch (DomainException) {
            $this->assertTrue(true);

            return;
        }

        $this->fail('Expected stale business facts to be rejected.');
    }
}
