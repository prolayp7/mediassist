<?php

namespace App\Services\Agent;

use App\Models\AgentActionOperationModel;
use App\Models\AgentPendingActionModel;
use App\Models\AvailabilitySlotModel;
use App\Services\AppointmentService;
use App\Services\AuditLogService;
use App\Services\AuthorizationService;
use App\Services\ConsultationCancellationService;
use App\Services\SlotHoldService;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class AgentPendingActionService
{
    public const TTL_SECONDS = 900;
    private BaseConnection $db;
    private AgentPendingActionModel $actionModel;
    private AgentActionOperationModel $operationModel;
    private AgentConversationService $conversationService;
    private AuthorizationService $authorizationService;
    private AuditLogService $auditLogService;
    private SlotHoldService $slotHoldService;
    private ConsultationCancellationService $cancellationService;
    private AppointmentService $appointmentService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AgentPendingActionModel $actionModel = null,
        ?AgentActionOperationModel $operationModel = null,
        ?AgentConversationService $conversationService = null,
        ?AuthorizationService $authorizationService = null,
        ?AuditLogService $auditLogService = null,
        ?SlotHoldService $slotHoldService = null,
        ?ConsultationCancellationService $cancellationService = null,
        ?AppointmentService $appointmentService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->actionModel = $actionModel
            ?? new AgentPendingActionModel($this->db);
        $this->operationModel = $operationModel
            ?? new AgentActionOperationModel($this->db);
        $this->conversationService = $conversationService
            ?? new AgentConversationService();
        $this->authorizationService = $authorizationService
            ?? new AuthorizationService();
        $this->auditLogService = $auditLogService
            ?? new AuditLogService(null, $this->db);
        $this->slotHoldService = $slotHoldService
            ?? new SlotHoldService($this->db);
        $this->cancellationService = $cancellationService
            ?? new ConsultationCancellationService($this->db);
        $this->appointmentService = $appointmentService
            ?? new AppointmentService($this->db);
    }

    public function createBookingRequest(
        int $userId,
        string $conversationId,
        int $availabilitySlotId,
        string $consultationMode
    ): array {
        $this->assertActiveOwnedConversation($userId, $conversationId);
        if (
            ! $this->authorizationService->hasRole($userId, 'patient')
            || ! $this->authorizationService->hasPermission(
                $userId,
                'appointments.create'
            )
        ) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
        if (
            $availabilitySlotId <= 0
            || ! in_array($consultationMode, ['in_person','video'], true)
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }

        $slot = (new AvailabilitySlotModel($this->db))->find(
            $availabilitySlotId
        );
        if (
            ! is_array($slot)
            || ($slot['status'] ?? null) !== 'available'
            || $slot['hold_expires_at'] !== null
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }

        $payload = [
            'availability_slot_id' => $availabilitySlotId,
            'consultation_mode' => $consultationMode,
        ];
        return $this->createAction(
            $userId,
            $conversationId,
            'create_booking_request',
            'availability_slot',
            $availabilitySlotId,
            $payload
        );
    }

    public function createCancellationRequest(
        int $userId,
        string $conversationId,
        int $appointmentId,
        ?string $reason = null
    ): array {
        $this->assertActiveOwnedConversation($userId, $conversationId);
        if (
            ! $this->authorizationService->hasRole($userId, 'patient')
            || ! $this->authorizationService->hasPermission(
                $userId,
                'appointments.cancel'
            )
        ) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }

        $appointment = $this->appointmentService->getAppointmentById(
            $appointmentId,
            $userId
        );
        $reason = $reason === null ? null : trim($reason);
        if (
            $reason !== null
            && (strlen($reason) > 500 || trim($reason) === '')
        ) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }

        $appointmentState = $this->db->query(
            'SELECT a.status, a.scheduled_start_at, a.scheduled_end_at,
                    a.availability_slot_id, a.consultation_mode
             FROM appointments a
             INNER JOIN patient_profiles pp
                ON pp.id = a.patient_profile_id
             WHERE a.id = ? AND pp.user_id = ?
             LIMIT 1',
            [$appointmentId, $userId]
        )->getRowArray();
        if ($appointmentState === null) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
        if (! in_array(
            $appointmentState['status'],
            ['pending', 'pending_payment', 'confirmed'],
            true
        )) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }

        $payload = [
            'appointment_id' => $appointmentId,
            'reason' => $reason,
            'expected_status' => (string) $appointmentState['status'],
            'expected_scheduled_start_at' =>
                (string) $appointmentState['scheduled_start_at'],
            'expected_scheduled_end_at' =>
                (string) $appointmentState['scheduled_end_at'],
            'expected_availability_slot_id' =>
                $appointmentState['availability_slot_id'] === null
                    ? null
                    : (int) $appointmentState['availability_slot_id'],
            'expected_consultation_mode' =>
                (string) $appointmentState['consultation_mode'],
        ];
        return $this->createAction(
            $userId,
            $conversationId,
            'cancel_consultation',
            'appointment',
            $appointmentId,
            $payload
        );
    }

    public function listForUser(int $userId): array
    {
        $this->expireOwnedPending($userId);
        $rows = $this->actionModel
            ->where('user_id', $userId)
            ->whereIn('status', [
                AgentPendingActionModel::PENDING_APPROVAL,
                AgentPendingActionModel::APPROVED,
                AgentPendingActionModel::EXECUTING,
                AgentPendingActionModel::COMPLETED,
                AgentPendingActionModel::FAILED,
                AgentPendingActionModel::REQUIRES_RECONCILIATION,
            ])
            ->orderBy('created_at', 'DESC')
            ->limit(20)
            ->findAll();

        return array_map(
            fn (array $row): array => $this->publicAction($row),
            $rows
        );
    }

    public function getForUser(int $userId, int $actionId): ?array
    {
        $row = $this->actionModel
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->first();
        if (! is_array($row)) {
            return null;
        }
        if (
            $row['status'] === AgentPendingActionModel::PENDING_APPROVAL
            && (new \DateTimeImmutable($row['expires_at']))
                <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
        ) {
            $this->expireAction($row);
            $row['status'] = AgentPendingActionModel::EXPIRED;
        }

        return $this->publicAction($row);
    }

    public function approve(int $userId, int $actionId): array
    {
        $row = $this->ownedRow($userId, $actionId);
        if ($row === null) {
            return $this->safeStatus($userId, $actionId);
        }

        $this->requireActionPermission($userId, $row['action_type']);
        if ($row['status'] === AgentPendingActionModel::PENDING_APPROVAL) {
            $row = $this->approvePendingAction($userId, $actionId);
            if ($row === null) {
                return $this->safeStatus($userId, $actionId);
            }
        } elseif ($row['status'] === AgentPendingActionModel::APPROVED) {
            $this->assertActiveOwnedConversation(
                $userId,
                (string) $row['conversation_id']
            );
            if ($this->isExpired($row['expires_at'])) {
                $this->expireApprovedAction($row);
                return $this->safeStatus($userId, $actionId);
            }
        } elseif (
            $row['status'] === AgentPendingActionModel::EXECUTING
            && $this->isLeaseExpired($row['lease_expires_at'])
        ) {
            $this->recoverExpiredExecutionsForAction($actionId);
            return $this->safeStatus($userId, $actionId);
        } else {
            return $this->safeStatus($userId, $actionId);
        }

        $execution = $this->executeApprovedAction($userId, $row);
        $current = $this->ownedRow($userId, $actionId);

        return $this->publicAction($current ?? $row) + [
            'execution' => $execution,
        ];
    }

    public function reject(int $userId, int $actionId): array
    {
        try {
            $this->beginTransactionOrFail();
            $locked = $this->db->query(
                'SELECT *, expires_at <= UTC_TIMESTAMP() AS is_expired
                 FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                 FOR UPDATE',
                [
                    $actionId,
                    $userId,
                    AgentPendingActionModel::PENDING_APPROVAL,
                ]
            )->getRowArray();
            if (! is_array($locked)) {
                $this->db->transRollback();
                return $this->safeStatus($userId, $actionId);
            }

            $expired = (int) $locked['is_expired'] === 1;
            $nextStatus = $expired
                ? AgentPendingActionModel::EXPIRED
                : AgentPendingActionModel::REJECTED;
            $changes = [
                'status' => $nextStatus,
                'version' => (int) $locked['version'] + 1,
            ];
            if (! $expired) {
                $changes['rejected_at'] = gmdate('Y-m-d H:i:s');
            }
            $this->updateActionOrFail(
                $actionId,
                $userId,
                AgentPendingActionModel::PENDING_APPROVAL,
                (int) $locked['version'],
                $changes
            );
            $this->auditOrFail(
                $userId,
                $expired
                    ? 'agent.pending_action.expired'
                    : 'agent.pending_action.rejected',
                $actionId,
                [
                    'action_type' => $locked['action_type'],
                    'outcome' => $expired ? 'expired' : 'rejected',
                ]
            );
            $this->commitOrFail();
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            if ($exception instanceof AgentToolException) {
                throw $exception;
            }
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }

        return $this->safeStatus($userId, $actionId);
    }

    private function executeApprovedAction(
        int $userId,
        array $approvedRow
    ): array {
        $claimed = $this->claimApprovedAction($userId, $approvedRow);
        if ($claimed === null) {
            return ['status' => 'not_executed'];
        }

        $actionId = (int) $claimed['id'];
        $leaseId = (string) $claimed['execution_lease_id'];
        $version = (int) $claimed['version'];

        try {
            $payload = $this->validatedPayload($claimed);
            $this->assertActiveOwnedConversation(
                $userId,
                (string) $claimed['conversation_id']
            );
            $this->requireActionPermission($userId, $claimed['action_type']);
            $this->validateBusinessFacts($userId, $claimed, $payload);
        } catch (Throwable) {
            $this->finishBeforeDispatch(
                $actionId,
                $userId,
                $leaseId,
                $version,
                'pre_execution_validation_failure'
            );
            return ['status' => 'failed'];
        }

        if (! $this->markDispatchStarted($claimed)) {
            $this->recoverExpiredExecutionsForAction($actionId);
            return ['status' => 'not_executed'];
        }
        if (! $this->hasLiveLease($claimed)) {
            $this->recoverExpiredExecutionsForAction($actionId);
            return ['status' => 'not_executed'];
        }

        try {
            if ($claimed['action_type'] === 'create_booking_request') {
                $this->slotHoldService->createHoldAndPayment(
                    $userId,
                    [
                        'availability_slot_id' =>
                            $payload['availability_slot_id'],
                        'consultation_mode' =>
                            $payload['consultation_mode'],
                        'idempotency_key' => $claimed['idempotency_key'],
                    ]
                );
            } else {
                $this->cancellationService->cancel(
                    $payload['appointment_id'],
                    $userId,
                    $payload['reason']
                );
            }
        } catch (Throwable) {
            $this->transitionToReconciliation(
                $actionId,
                $userId,
                $leaseId,
                $version,
                'business_outcome_unknown'
            );
            return ['status' => 'reconciliation_required'];
        }

        try {
            if (! $this->completeExecution(
                $actionId,
                $userId,
                $leaseId,
                $version
            )) {
                $this->transitionToReconciliation(
                    $actionId,
                    $userId,
                    $leaseId,
                    $version,
                    'lease_lost_after_operation'
                );
                return ['status' => 'reconciliation_required'];
            }
        } catch (Throwable) {
            $this->transitionToReconciliation(
                $actionId,
                $userId,
                $leaseId,
                $version,
                'result_persistence_uncertain'
            );
            return ['status' => 'reconciliation_required'];
        }

        return ['status' => 'completed'];
    }

    private function claimApprovedAction(
        int $userId,
        array $approvedRow
    ): ?array {
        $actionId = (int) $approvedRow['id'];
        $this->beginTransactionOrFail();
        try {
            $locked = $this->db->query(
                'SELECT *, expires_at <= UTC_TIMESTAMP() AS is_expired
                 FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                 FOR UPDATE',
                [
                    $actionId,
                    $userId,
                    AgentPendingActionModel::APPROVED,
                ]
            )->getRowArray();
            if (! is_array($locked)) {
                $this->db->transRollback();
                return null;
            }

            if ((int) $locked['is_expired'] === 1) {
                $this->updateActionOrFail(
                    $actionId,
                    $userId,
                    AgentPendingActionModel::APPROVED,
                    (int) $locked['version'],
                    [
                        'status' => AgentPendingActionModel::EXPIRED,
                        'version' => (int) $locked['version'] + 1,
                    ]
                );
                $this->auditOrFail(
                    $userId,
                    'agent.pending_action.expired',
                    $actionId,
                    [
                        'action_type' => $locked['action_type'],
                        'outcome' => 'expired_before_execution',
                    ]
                );
                $this->commitOrFail();
                return null;
            }

            $this->assertActiveOwnedConversation(
                $userId,
                (string) $locked['conversation_id']
            );
            $this->requireActionPermission($userId, $locked['action_type']);
            $payload = $this->validatedPayload($locked);
            $payloadHash = hash(
                'sha256',
                (string) $locked['payload_json']
            );
            $leaseId = bin2hex(random_bytes(32));
            $ownerToken = bin2hex(random_bytes(24));
            $operationKey = substr(
                hash(
                    'sha256',
                    $locked['action_type'] . ':' . $actionId
                ),
                0,
                64
            );
            $providerKey = 'pending-' . $actionId . '-'
                . substr(hash('sha256', $locked['idempotency_key']), 0, 32);

            $claimed = $this->db->query(
                'UPDATE agent_pending_actions
                 SET status = ?,
                     executing_owner = ?,
                     execution_lease_id = ?,
                     lease_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 300 SECOND),
                     executed_at = UTC_TIMESTAMP(),
                     version = version + 1,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND version = ? AND expires_at > UTC_TIMESTAMP()',
                [
                    AgentPendingActionModel::EXECUTING,
                    $ownerToken,
                    $leaseId,
                    $actionId,
                    $userId,
                    AgentPendingActionModel::APPROVED,
                    (int) $locked['version'],
                ]
            );
            if (
                $claimed === false
                || $this->db->affectedRows() !== 1
            ) {
                $this->db->transRollback();
                return null;
            }

            $inserted = $this->operationModel->insert([
                'pending_action_id' => $actionId,
                'operation_key' => $operationKey,
                'provider' => 'mediassist',
                'provider_idempotency_key' => $providerKey,
                'request_payload_hash' => $payloadHash,
                'status' => 'CLAIMED',
                'attempt_count' => 1,
                'started_at' => gmdate('Y-m-d H:i:s'),
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if (! $inserted || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to persist the execution claim.'
                );
            }

            $this->auditOrFail(
                $userId,
                'agent.pending_action.execution_claimed',
                $actionId,
                [
                    'action_type' => $locked['action_type'],
                    'outcome' => 'claimed',
                ]
            );
            $this->commitOrFail();

            return array_merge($locked, [
                'status' => AgentPendingActionModel::EXECUTING,
                'execution_lease_id' => $leaseId,
                'executing_owner' => $ownerToken,
                'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 300),
                'version' => (int) $locked['version'] + 1,
            ]);
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function markDispatchStarted(array $claimed): bool
    {
        $this->beginTransactionOrFail();
        try {
            $action = $this->db->query(
                'SELECT id FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND execution_lease_id = ? AND version = ?
                   AND lease_expires_at > UTC_TIMESTAMP()
                 FOR UPDATE',
                [
                    (int) $claimed['id'],
                    (int) $claimed['user_id'],
                    AgentPendingActionModel::EXECUTING,
                    $claimed['execution_lease_id'],
                    (int) $claimed['version'],
                ]
            )->getRowArray();
            if (! is_array($action)) {
                $this->db->transRollback();
                return false;
            }

            $updated = $this->db->table('agent_action_operations')
                ->where('pending_action_id', (int) $claimed['id'])
                ->where('status', 'CLAIMED')
                ->update([
                    'status' => 'DISPATCHING',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            if (! $updated || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to persist the operation dispatch marker.'
                );
            }
            $this->commitOrFail();
            return true;
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function hasLiveLease(array $claimed): bool
    {
        return $this->db->query(
            'SELECT 1 FROM agent_pending_actions
             WHERE id = ? AND user_id = ? AND status = ?
               AND execution_lease_id = ? AND version = ?
               AND lease_expires_at > UTC_TIMESTAMP()
             LIMIT 1',
            [
                (int) $claimed['id'],
                (int) $claimed['user_id'],
                AgentPendingActionModel::EXECUTING,
                $claimed['execution_lease_id'],
                (int) $claimed['version'],
            ]
        )->getNumRows() === 1;
    }

    private function completeExecution(
        int $actionId,
        int $userId,
        string $leaseId,
        int $version
    ): bool {
        $this->beginTransactionOrFail();
        try {
            $action = $this->db->query(
                'SELECT action_type FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND execution_lease_id = ? AND version = ?
                   AND lease_expires_at > UTC_TIMESTAMP()
                 FOR UPDATE',
                [
                    $actionId,
                    $userId,
                    AgentPendingActionModel::EXECUTING,
                    $leaseId,
                    $version,
                ]
            )->getRowArray();
            if (! is_array($action)) {
                $this->db->transRollback();
                return false;
            }

            $updated = $this->db->query(
                'UPDATE agent_action_operations
                 SET status = ?, result_category = ?, completed_at = UTC_TIMESTAMP(),
                     updated_at = UTC_TIMESTAMP()
                 WHERE pending_action_id = ? AND status = ?',
                ['SUCCEEDED', 'completed', $actionId, 'DISPATCHING']
            );
            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to persist the operation result.'
                );
            }

            $updated = $this->db->query(
                'UPDATE agent_pending_actions
                 SET status = ?, completed_at = UTC_TIMESTAMP(),
                     version = version + 1, updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND execution_lease_id = ? AND version = ?
                   AND lease_expires_at > UTC_TIMESTAMP()',
                [
                    AgentPendingActionModel::COMPLETED,
                    $actionId,
                    $userId,
                    AgentPendingActionModel::EXECUTING,
                    $leaseId,
                    $version,
                ]
            );
            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Execution lease was lost before finalization.'
                );
            }

            $this->auditOrFail(
                $userId,
                'agent.pending_action.execution_succeeded',
                $actionId,
                [
                    'action_type' => $action['action_type'],
                    'outcome' => 'completed',
                ]
            );
            $this->commitOrFail();
            return true;
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function finishBeforeDispatch(
        int $actionId,
        int $userId,
        string $leaseId,
        int $version,
        string $category
    ): void {
        $this->beginTransactionOrFail();
        try {
            $row = $this->lockExecutingAction(
                $actionId,
                $userId,
                $leaseId,
                $version
            );
            if ($row === null) {
                $this->db->transRollback();
                return;
            }

            $operation = $this->db->query(
                'SELECT status FROM agent_action_operations
                 WHERE pending_action_id = ? FOR UPDATE',
                [$actionId]
            )->getRowArray();
            if (($operation['status'] ?? null) !== 'CLAIMED') {
                $this->db->transRollback();
                $this->transitionToReconciliation(
                    $actionId,
                    $userId,
                    $leaseId,
                    $version,
                    'unexpected_dispatch_state'
                );
                return;
            }

            $this->updateExecutionState(
                $row,
                AgentPendingActionModel::FAILED,
                'FAILED',
                $category
            );
            $this->auditOrFail(
                $userId,
                'agent.pending_action.execution_failed',
                $actionId,
                [
                    'action_type' => $row['action_type'],
                    'outcome' => 'proven_not_started',
                ]
            );
            $this->commitOrFail();
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function transitionToReconciliation(
        int $actionId,
        int $userId,
        string $leaseId,
        int $version,
        string $category
    ): bool {
        $this->beginTransactionOrFail();
        try {
            $row = $this->lockExecutingAction(
                $actionId,
                $userId,
                $leaseId,
                $version
            );
            if ($row === null) {
                $this->db->transRollback();
                return false;
            }

            $this->updateExecutionState(
                $row,
                AgentPendingActionModel::REQUIRES_RECONCILIATION,
                'RECONCILIATION_REQUIRED',
                $category
            );
            $this->auditOrFail(
                $userId,
                'agent.pending_action.reconciliation_required',
                $actionId,
                [
                    'action_type' => $row['action_type'],
                    'outcome' => 'reconciliation_required',
                ]
            );
            $this->commitOrFail();
            return true;
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    public function recoverExpiredExecutions(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException(
                'Recovery batch size must be between 1 and 1000.'
            );
        }

        $rows = $this->db->query(
            'SELECT id FROM agent_pending_actions
             WHERE status = ?
               AND (lease_expires_at IS NULL
                    OR lease_expires_at <= UTC_TIMESTAMP())
             ORDER BY lease_expires_at, id
             LIMIT ?',
            [AgentPendingActionModel::EXECUTING, $limit]
        )->getResultArray();
        $result = ['checked' => 0, 'not_started' => 0, 'reconciliation_required' => 0];

        foreach ($rows as $row) {
            $recovery = $this->recoverExpiredExecutionsForAction(
                (int) $row['id']
            );
            if ($recovery === null) {
                continue;
            }
            $result['checked']++;
            $result[$recovery]++;
        }

        return $result;
    }

    private function recoverExpiredExecutionsForAction(int $actionId): ?string
    {
        $this->beginTransactionOrFail();
        try {
            $row = $this->db->query(
                'SELECT * FROM agent_pending_actions
                 WHERE id = ? AND status = ?
                   AND (lease_expires_at IS NULL
                        OR lease_expires_at <= UTC_TIMESTAMP())
                 FOR UPDATE',
                [$actionId, AgentPendingActionModel::EXECUTING]
            )->getRowArray();
            if (! is_array($row)) {
                $this->db->transRollback();
                return null;
            }

            $operation = $this->db->query(
                'SELECT * FROM agent_action_operations
                 WHERE pending_action_id = ? FOR UPDATE',
                [$actionId]
            )->getRowArray();
            $provenNotStarted = ($operation['status'] ?? null) === 'CLAIMED';
            $newStatus = $provenNotStarted
                ? AgentPendingActionModel::FAILED
                : AgentPendingActionModel::REQUIRES_RECONCILIATION;
            $operationStatus = $provenNotStarted
                ? 'FAILED'
                : 'RECONCILIATION_REQUIRED';
            $category = $provenNotStarted
                ? 'lease_expired_before_dispatch'
                : 'lease_expired_after_dispatch_marker';

            $updated = $this->db->query(
                'UPDATE agent_pending_actions
                 SET status = ?, failure_category = ?, failed_at = UTC_TIMESTAMP(),
                     version = version + 1, updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND execution_lease_id = ? AND version = ?
                   AND (lease_expires_at IS NULL
                        OR lease_expires_at <= UTC_TIMESTAMP())',
                [
                    $newStatus,
                    $category,
                    $actionId,
                    (int) $row['user_id'],
                    AgentPendingActionModel::EXECUTING,
                    $row['execution_lease_id'],
                    (int) $row['version'],
                ]
            );
            if ($updated === false || $this->db->affectedRows() !== 1) {
                $this->db->transRollback();
                return null;
            }

            if (is_array($operation)
                && in_array(
                    $operation['status'],
                    ['CLAIMED', 'DISPATCHING'],
                    true
                )
            ) {
                $operationUpdated = $this->db->query(
                    'UPDATE agent_action_operations
                     SET status = ?, result_category = ?,
                         completed_at = UTC_TIMESTAMP(),
                         updated_at = UTC_TIMESTAMP()
                     WHERE id = ? AND status = ?',
                    [
                        $operationStatus,
                        $category,
                        (int) $operation['id'],
                        $operation['status'],
                    ]
                );
                if (
                    $operationUpdated === false
                    || $this->db->affectedRows() !== 1
                ) {
                    throw new RuntimeException(
                        'Unable to persist the recovery outcome.'
                    );
                }
            }

            $this->auditOrFail(
                null,
                'agent.pending_action.recovery_attempted',
                $actionId,
                [
                    'action_type' => $row['action_type'],
                    'outcome' => $provenNotStarted
                        ? 'proven_not_started'
                        : 'reconciliation_required',
                ]
            );
            if ($provenNotStarted) {
                $this->auditOrFail(
                        null,
                        'agent.pending_action.execution_failed',
                        $actionId,
                        [
                            'action_type' => $row['action_type'],
                            'outcome' => 'proven_not_started',
                        ]
                );
            } else {
                $this->auditOrFail(
                    null,
                    'agent.pending_action.reconciliation_required',
                    $actionId,
                    [
                        'action_type' => $row['action_type'],
                        'outcome' => 'lease_expired',
                    ]
                );
            }
            $this->commitOrFail();
            return $provenNotStarted
                ? 'not_started'
                : 'reconciliation_required';
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function lockExecutingAction(
        int $actionId,
        int $userId,
        string $leaseId,
        int $version
    ): ?array {
        return $this->db->query(
            'SELECT * FROM agent_pending_actions
             WHERE id = ? AND user_id = ? AND status = ?
               AND execution_lease_id = ? AND version = ?
             FOR UPDATE',
            [
                $actionId,
                $userId,
                AgentPendingActionModel::EXECUTING,
                $leaseId,
                $version,
            ]
        )->getRowArray();
    }

    private function updateExecutionState(
        array $row,
        string $actionStatus,
        string $operationStatus,
        string $category
    ): void {
        $updated = $this->db->query(
            'UPDATE agent_pending_actions
             SET status = ?, failure_category = ?, failed_at = UTC_TIMESTAMP(),
                 version = version + 1, updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND user_id = ? AND status = ?
               AND execution_lease_id = ? AND version = ?',
            [
                $actionStatus,
                $category,
                (int) $row['id'],
                (int) $row['user_id'],
                AgentPendingActionModel::EXECUTING,
                $row['execution_lease_id'],
                (int) $row['version'],
            ]
        );
        if ($updated === false || $this->db->affectedRows() !== 1) {
            throw new RuntimeException(
                'Execution state changed before it could be finalized.'
            );
        }

        $updated = $this->db->query(
            'UPDATE agent_action_operations
             SET status = ?, result_category = ?, completed_at = UTC_TIMESTAMP(),
                 updated_at = UTC_TIMESTAMP()
             WHERE pending_action_id = ? AND status IN (?, ?)',
            [
                $operationStatus,
                $category,
                (int) $row['id'],
                'CLAIMED',
                'DISPATCHING',
            ]
        );
        if ($updated === false || $this->db->affectedRows() !== 1) {
            throw new RuntimeException(
                'Operation state changed before it could be finalized.'
            );
        }
    }

    private function createAction(
        int $userId,
        string $conversationId,
        string $actionType,
        string $targetType,
        int $targetId,
        array $payload
    ): array {
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (! is_string($canonical)) {
            throw new AgentToolException(
                AgentToolException::INVALID_ARGUMENTS
            );
        }
        $idempotencyKey = 'pending-' . bin2hex(random_bytes(24));
        $expiresAt = gmdate(
            'Y-m-d H:i:s',
            time() + self::TTL_SECONDS
        );

        try {
            $this->beginTransactionOrFail();
            $id = $this->actionModel->insert([
                'user_id' => $userId,
                'conversation_id' => $conversationId,
                'action_type' => $actionType,
                'target_entity_type' => $targetType,
                'target_entity_id' => $targetId,
                'payload_json' => $canonical,
                'payload_hash' => hash('sha256', $canonical),
                'status' => AgentPendingActionModel::PENDING_APPROVAL,
                'idempotency_key' => $idempotencyKey,
                'expires_at' => $expiresAt,
                'version' => 1,
            ], true);
            if (! is_int($id) || $id <= 0) {
                throw new RuntimeException(
                    'Unable to persist the pending action.'
                );
            }

            $this->auditOrFail(
                $userId,
                'agent.pending_action.created',
                $id,
                [
                    'action_type' => $actionType,
                    'outcome' => 'created',
                ]
            );
            $this->commitOrFail();
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            if ($exception instanceof AgentToolException) {
                throw $exception;
            }
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }

        $row = $this->actionModel->find($id);
        if (! is_array($row)) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
        return $this->publicAction($row);
    }

    private function approvePendingAction(
        int $userId,
        int $actionId
    ): ?array {
        $this->beginTransactionOrFail();
        try {
            $locked = $this->db->query(
                'SELECT *, expires_at <= UTC_TIMESTAMP() AS is_expired
                 FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                 FOR UPDATE',
                [
                    $actionId,
                    $userId,
                    AgentPendingActionModel::PENDING_APPROVAL,
                ]
            )->getRowArray();
            if (! is_array($locked)) {
                $this->db->transRollback();
                return null;
            }

            if ((int) $locked['is_expired'] === 1) {
                $this->updateActionOrFail(
                    $actionId,
                    $userId,
                    AgentPendingActionModel::PENDING_APPROVAL,
                    (int) $locked['version'],
                    [
                        'status' => AgentPendingActionModel::EXPIRED,
                        'version' => (int) $locked['version'] + 1,
                    ]
                );
                $this->auditOrFail(
                    $userId,
                    'agent.pending_action.expired',
                    $actionId,
                    [
                        'action_type' => $locked['action_type'],
                        'outcome' => 'expired_before_approval',
                    ]
                );
                $this->commitOrFail();
                return null;
            }

            $this->assertActiveOwnedConversation(
                $userId,
                (string) $locked['conversation_id']
            );
            try {
                $this->requireActionPermission(
                    $userId,
                    $locked['action_type']
                );
                $this->validatedPayload($locked);
            } catch (Throwable $exception) {
                if ($exception instanceof AgentToolException) {
                    throw $exception;
                }
                $this->updateActionOrFail(
                    $actionId,
                    $userId,
                    AgentPendingActionModel::PENDING_APPROVAL,
                    (int) $locked['version'],
                    [
                        'status' => AgentPendingActionModel::FAILED,
                        'failure_category' => 'invalid_immutable_payload',
                        'failed_at' => gmdate('Y-m-d H:i:s'),
                        'version' => (int) $locked['version'] + 1,
                    ]
                );
                $this->auditOrFail(
                    $userId,
                    'agent.pending_action.execution_failed',
                    $actionId,
                    [
                        'action_type' => $locked['action_type'],
                        'outcome' => 'invalid_immutable_payload',
                    ]
                );
                $this->commitOrFail();
                return null;
            }

            $updated = $this->db->query(
                'UPDATE agent_pending_actions
                 SET status = ?, approved_at = UTC_TIMESTAMP(),
                     version = version + 1, updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND version = ? AND expires_at > UTC_TIMESTAMP()',
                [
                    AgentPendingActionModel::APPROVED,
                    $actionId,
                    $userId,
                    AgentPendingActionModel::PENDING_APPROVAL,
                    (int) $locked['version'],
                ]
            );
            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Pending action expired or changed during approval.'
                );
            }
            $this->auditOrFail(
                $userId,
                'agent.pending_action.approved',
                $actionId,
                [
                    'action_type' => $locked['action_type'],
                    'outcome' => 'approved',
                ]
            );
            $this->commitOrFail();

            return array_merge($locked, [
                'status' => AgentPendingActionModel::APPROVED,
                'version' => (int) $locked['version'] + 1,
            ]);
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            if ($exception instanceof AgentToolException) {
                throw $exception;
            }
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
    }

    private function expireApprovedAction(array $row): void
    {
        $this->beginTransactionOrFail();
        try {
            $locked = $this->db->query(
                'SELECT * FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND expires_at <= UTC_TIMESTAMP()
                 FOR UPDATE',
                [
                    (int) $row['id'],
                    (int) $row['user_id'],
                    AgentPendingActionModel::APPROVED,
                ]
            )->getRowArray();
            if (! is_array($locked)) {
                $this->db->transRollback();
                return;
            }

            $this->updateActionOrFail(
                (int) $locked['id'],
                (int) $locked['user_id'],
                AgentPendingActionModel::APPROVED,
                (int) $locked['version'],
                [
                    'status' => AgentPendingActionModel::EXPIRED,
                    'version' => (int) $locked['version'] + 1,
                ]
            );
            $this->auditOrFail(
                (int) $locked['user_id'],
                'agent.pending_action.expired',
                (int) $locked['id'],
                [
                    'action_type' => $locked['action_type'],
                    'outcome' => 'expired_before_execution',
                ]
            );
            $this->commitOrFail();
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function validateBusinessFacts(
        int $userId,
        array $row,
        array $payload
    ): void {
        if ($row['action_type'] === 'create_booking_request') {
            $slot = $this->db->query(
                'SELECT status, hold_expires_at, starts_at_utc
                 FROM availability_slots
                 WHERE id = ? LIMIT 1',
                [$payload['availability_slot_id']]
            )->getRowArray();
            if (
                $slot === null
                || $slot['status'] !== 'available'
                || $slot['hold_expires_at'] !== null
                || strtotime($slot['starts_at_utc'] . ' UTC') <= time()
            ) {
                throw new DomainException(
                    'The proposed availability is no longer bookable.'
                );
            }
            return;
        }

        $current = $this->db->query(
            'SELECT a.status, a.scheduled_start_at, a.scheduled_end_at,
                    a.availability_slot_id, a.consultation_mode
             FROM appointments a
             INNER JOIN patient_profiles pp
                ON pp.id = a.patient_profile_id
             WHERE a.id = ? AND pp.user_id = ?
             LIMIT 1',
            [$payload['appointment_id'], $userId]
        )->getRowArray();
        if (
            $current === null
            || $current['status'] !== $payload['expected_status']
            || $current['scheduled_start_at']
                !== $payload['expected_scheduled_start_at']
            || $current['scheduled_end_at']
                !== $payload['expected_scheduled_end_at']
            || ($current['availability_slot_id'] === null
                ? null
                : (int) $current['availability_slot_id'])
                !== $payload['expected_availability_slot_id']
            || $current['consultation_mode']
                !== $payload['expected_consultation_mode']
            || ! in_array(
                $current['status'],
                [
                    'pending',
                    'pending_payment',
                    'confirmed',
                ],
                true
            )
        ) {
            throw new DomainException(
                'The consultation changed after this proposal was created.'
            );
        }

        $this->appointmentService->authorizeCancellation(
            $payload['appointment_id'],
            $userId
        );
    }

    private function validatedPayload(array $row): array
    {
        $serialized = (string) ($row['payload_json'] ?? '');
        $storedHash = (string) ($row['payload_hash'] ?? '');
        if (
            $serialized === ''
            || ! preg_match('/^[a-f0-9]{64}$/D', $storedHash)
            || ! hash_equals($storedHash, hash('sha256', $serialized))
        ) {
            throw new DomainException('Pending action payload integrity failed.');
        }

        $payload = json_decode(
            $serialized,
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        if (! is_array($payload)) {
            throw new DomainException('Pending action payload is invalid.');
        }

        if ($row['action_type'] === 'create_booking_request') {
            $keys = ['availability_slot_id', 'consultation_mode'];
            if (
                array_diff(array_keys($payload), $keys) !== []
                || array_diff($keys, array_keys($payload)) !== []
                || ! is_int($payload['availability_slot_id'] ?? null)
                || $payload['availability_slot_id'] <= 0
                || ! in_array(
                    $payload['consultation_mode'] ?? null,
                    ['in_person', 'video'],
                    true
                )
                || $row['target_entity_type'] !== 'availability_slot'
                || (int) $row['target_entity_id']
                    !== $payload['availability_slot_id']
            ) {
                throw new DomainException('Booking proposal is invalid.');
            }
            return $payload;
        }

        if ($row['action_type'] === 'cancel_consultation') {
            $keys = [
                'appointment_id',
                'reason',
                'expected_status',
                'expected_scheduled_start_at',
                'expected_scheduled_end_at',
                'expected_availability_slot_id',
                'expected_consultation_mode',
            ];
            if (
                array_diff(array_keys($payload), $keys) !== []
                || array_diff($keys, array_keys($payload)) !== []
                || ! is_int($payload['appointment_id'] ?? null)
                || $payload['appointment_id'] <= 0
                || (
                    $payload['reason'] !== null
                    && (! is_string($payload['reason'])
                        || strlen($payload['reason']) > 500)
                )
                || ! is_string($payload['expected_status'] ?? null)
                || ! is_string(
                    $payload['expected_scheduled_start_at'] ?? null
                )
                || ! is_string(
                    $payload['expected_scheduled_end_at'] ?? null
                )
                || ! (
                    $payload['expected_availability_slot_id'] === null
                    || (is_int($payload['expected_availability_slot_id'])
                        && $payload['expected_availability_slot_id'] > 0)
                )
                || ! in_array(
                    $payload['expected_consultation_mode'] ?? null,
                    ['in_person', 'video'],
                    true
                )
                || $row['target_entity_type'] !== 'appointment'
                || (int) $row['target_entity_id']
                    !== $payload['appointment_id']
            ) {
                throw new DomainException('Cancellation proposal is invalid.');
            }
            return $payload;
        }

        throw new DomainException('Pending action type is invalid.');
    }

    private function requireActionPermission(
        int $userId,
        string $actionType
    ): void {
        $permission = match ($actionType) {
            'create_booking_request' => 'appointments.create',
            'cancel_consultation' => 'appointments.cancel',
            default => null,
        };
        if (
            $permission === null
            || ! $this->authorizationService->hasRole($userId, 'patient')
            || ! $this->authorizationService->hasPermission(
                $userId,
                $permission
            )
        ) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
    }

    private function assertActiveOwnedConversation(
        int $userId,
        ?string $conversationId
    ): void {
        if (
            ! is_string($conversationId)
            || ! $this->conversationService->owns(
                $conversationId,
                $userId
            )
        ) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
        $user = $this->db->table('users')
            ->select('id')
            ->where('id', $userId)
            ->where('status', 'active')
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();
        if (! is_array($user)) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
    }

    private function ownedRow(
        int $userId,
        int $actionId
    ): ?array {
        $row = $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();
        return is_array($row) ? $row : null;
    }

    private function expireOwnedPending(int $userId): void
    {
        $rows = $this->actionModel
            ->where('user_id', $userId)
            ->where('status', AgentPendingActionModel::PENDING_APPROVAL)
            ->findAll();
        foreach ($rows as $row) {
            if ($this->isExpired($row['expires_at'])) {
                $this->expireAction($row);
            }
        }
    }

    private function expireAction(array $row): void
    {
        $this->beginTransactionOrFail();
        try {
            $locked = $this->db->query(
                'SELECT * FROM agent_pending_actions
                 WHERE id = ? AND user_id = ? AND status = ?
                   AND expires_at <= UTC_TIMESTAMP()
                 FOR UPDATE',
                [
                    (int) $row['id'],
                    (int) $row['user_id'],
                    AgentPendingActionModel::PENDING_APPROVAL,
                ]
            )->getRowArray();
            if (! is_array($locked)) {
                $this->db->transRollback();
                return;
            }
            $this->updateActionOrFail(
                (int) $locked['id'],
                (int) $locked['user_id'],
                AgentPendingActionModel::PENDING_APPROVAL,
                (int) $locked['version'],
                [
                    'status' => AgentPendingActionModel::EXPIRED,
                    'version' => (int) $locked['version'] + 1,
                ]
            );
            $this->auditOrFail(
                (int) $locked['user_id'],
                'agent.pending_action.expired',
                (int) $locked['id'],
                [
                    'action_type' => $locked['action_type'],
                    'outcome' => 'expired',
                ]
            );
            $this->commitOrFail();
        } catch (Throwable $exception) {
            $this->rollbackIfActive();
            throw $exception;
        }
    }

    private function safeStatus(int $userId, int $actionId): array
    {
        $row = $this->actionModel
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->first();
        return $row === null
            ? [
                'id' => $actionId,
                'status' => 'NOT_FOUND',
                'action_type' => null,
                'summary' => null,
                'expires_at' => null,
            ]
            : $this->publicAction($row);
    }

    private function publicAction(array $row): array
    {
        $serialized = (string) ($row['payload_json'] ?? '');
        $payloadHash = (string) ($row['payload_hash'] ?? '');
        if (
            $serialized === ''
            || ! preg_match('/^[a-f0-9]{64}$/D', $payloadHash)
            || ! hash_equals($payloadHash, hash('sha256', $serialized))
        ) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
        try {
            $payload = json_decode(
                $serialized,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (Throwable) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
        if (! is_array($payload)) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
        if (! in_array(
            $row['action_type'],
            ['create_booking_request', 'cancel_consultation'],
            true
        )) {
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }
        $summary = $row['action_type'] === 'create_booking_request'
            ? [
                'availability_slot_id' =>
                    (int) ($payload['availability_slot_id'] ?? 0),
                'consultation_mode' =>
                    (string) ($payload['consultation_mode'] ?? ''),
            ]
            : [
                'appointment_id' =>
                    (int) ($payload['appointment_id'] ?? 0),
            ];

        return [
            'id' => (int) $row['id'],
            'action_type' => (string) $row['action_type'],
            'status' => (string) $row['status'],
            'conversation_id' => (string) $row['conversation_id'],
            'summary' => $summary,
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    private function commitOrFail(): void
    {
        if (
            ! $this->db->transStatus()
            || ! $this->db->transCommit()
        ) {
            $this->rollbackIfActive();
            throw new RuntimeException(
                'Unable to commit pending-action state.'
            );
        }
    }

    private function updateActionOrFail(
        int $actionId,
        int $userId,
        string $status,
        int $version,
        array $changes
    ): void {
        $updated = $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->where('status', $status)
            ->where('version', $version)
            ->update($changes + ['updated_at' => gmdate('Y-m-d H:i:s')]);
        if (! $updated || $this->db->affectedRows() !== 1) {
            throw new RuntimeException(
                'Pending action changed before the state update.'
            );
        }
    }

    private function auditOrFail(
        ?int $userId,
        string $event,
        int $actionId,
        array $metadata
    ): void {
        try {
            $auditId = $this->auditLogService->record(
                $userId,
                $event,
                'agent_pending_action',
                $actionId,
                metadata: $metadata
            );
        } catch (Throwable) {
            throw new AgentToolException(
                AgentToolException::AUDIT_FAILURE
            );
        }
        if ($auditId <= 0) {
            throw new AgentToolException(
                AgentToolException::AUDIT_FAILURE
            );
        }
    }

    private function isExpired(string $timestamp): bool
    {
        return new \DateTimeImmutable(
            $timestamp,
            new \DateTimeZone('UTC')
        ) <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function isLeaseExpired(?string $timestamp): bool
    {
        return $timestamp === null || $this->isExpired($timestamp);
    }

    private function rollbackIfActive(): void
    {
        if ($this->db->transDepth > 0) {
            $this->db->transRollback();
        }
    }

    private function beginTransactionOrFail(): void
    {
        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin pending-action transaction.'
            );
        }
    }
}
