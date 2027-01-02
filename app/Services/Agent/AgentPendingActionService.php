<?php

namespace App\Services\Agent;

use App\Models\AgentActionOperationModel;
use App\Models\AgentPendingActionModel;
use App\Models\AvailabilitySlotModel;
use App\Models\UserModel;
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
        $this->db ??= Database::connect();
        $this->actionModel ??= new AgentPendingActionModel($this->db);
        $this->operationModel ??= new AgentActionOperationModel($this->db);
        $this->conversationService ??= new AgentConversationService();
        $this->authorizationService ??= new AuthorizationService();
        $this->auditLogService ??= new AuditLogService(null, $this->db);
        $this->slotHoldService ??= new SlotHoldService($this->db);
        $this->cancellationService ??= new ConsultationCancellationService(
            $this->db
        );
        $this->appointmentService ??= new AppointmentService($this->db);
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

        $slot = (new AvailabilitySlotModel($this->db))
            ->find($availabilitySlotId);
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

        $payload = [
            'appointment_id' => $appointmentId,
            'reason' => $reason,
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
        $row = $this->ownedPendingRow($userId, $actionId);
        if ($row === null) {
            return $this->safeStatus($userId, $actionId);
        }
        if (
            ! $this->authorizationService->hasPermission(
                $userId,
                $row['action_type'] === 'create_booking_request'
                    ? 'appointments.create'
                    : 'appointments.cancel'
            )
        ) {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }

        $this->db->transBegin();
        $locked = $this->db->query(
            'SELECT * FROM agent_pending_actions
             WHERE id = ? AND user_id = ? AND status = ? AND expires_at > UTC_TIMESTAMP()
             FOR UPDATE',
            [$actionId, $userId, AgentPendingActionModel::PENDING_APPROVAL]
        )->getRowArray();
        if (! is_array($locked)) {
            $this->db->transRollback();
            return $this->safeStatus($userId, $actionId);
        }
        $updated = $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->where('status', AgentPendingActionModel::PENDING_APPROVAL)
            ->where('expires_at >', date('Y-m-d H:i:s', time()))
            ->update([
                'status' => AgentPendingActionModel::APPROVED,
                'approved_at' => date('Y-m-d H:i:s'),
                'version' => ((int) $locked['version']) + 1,
            ]);
        if (! $updated) {
            $this->db->transRollback();
            return $this->safeStatus($userId, $actionId);
        }
        $this->commitOrFail();

        try {
            $audit = $this->auditLogService->record(
                $userId,
                'agent.pending_action.approved',
                'agent_pending_action',
                $actionId,
                metadata: [
                    'action_type' => $locked['action_type'],
                    'outcome' => 'approved',
                ]
            );
            if (! is_int($audit) || $audit <= 0) {
                throw new RuntimeException('Audit failure.');
            }
        } catch (Throwable) {
            $this->markFailure(
                $actionId,
                $userId,
                (int) $locked['version'] + 1,
                'audit_failure'
            );
            throw new AgentToolException(
                AgentToolException::AUDIT_FAILURE
            );
        }

        $result = $this->executeClaimedAction(
            $actionId,
            $userId,
            $locked
        );
        return $this->publicAction(
            $this->actionModel->find($actionId) ?: $locked
        ) + ['execution' => $result];
    }

    public function reject(int $userId, int $actionId): array
    {
        $this->db->transBegin();
        $locked = $this->db->query(
            'SELECT * FROM agent_pending_actions
             WHERE id = ? AND user_id = ? AND status = ?
             FOR UPDATE',
            [$actionId, $userId, AgentPendingActionModel::PENDING_APPROVAL]
        )->getRowArray();
        if (! is_array($locked)) {
            $this->db->transRollback();
            return $this->safeStatus($userId, $actionId);
        }
        if (
            (new \DateTimeImmutable($locked['expires_at']))
                <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
        ) {
            $this->db->table('agent_pending_actions')
                ->where('id', $actionId)
                ->update([
                    'status' => AgentPendingActionModel::EXPIRED,
                    'version' => ((int) $locked['version']) + 1,
                ]);
            $this->commitOrFail();
            return $this->safeStatus($userId, $actionId);
        }
        $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->where('status', AgentPendingActionModel::PENDING_APPROVAL)
            ->update([
                'status' => AgentPendingActionModel::REJECTED,
                'rejected_at' => date('Y-m-d H:i:s'),
                'version' => ((int) $locked['version']) + 1,
            ]);
        try {
            $this->auditLogService->record(
                $userId,
                'agent.pending_action.rejected',
                'agent_pending_action',
                $actionId,
                metadata: [
                    'action_type' => $locked['action_type'],
                    'outcome' => 'rejected',
                ]
            );
        } catch (Throwable) {
            $this->db->transRollback();
            throw new AgentToolException(
                AgentToolException::AUDIT_FAILURE
            );
        }
        $this->commitOrFail();
        return $this->safeStatus($userId, $actionId);
    }

    private function executeClaimedAction(
        int $actionId,
        int $userId,
        array $approvedRow
    ): array {
        $leaseId = bin2hex(random_bytes(16));
        $leaseExpires = date(
            'Y-m-d H:i:s',
            time() + 300
        );
        $this->db->transBegin();
        $claimed = $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->where('status', AgentPendingActionModel::APPROVED)
            ->where('expires_at >', date('Y-m-d H:i:s'))
            ->update([
                'status' => AgentPendingActionModel::EXECUTING,
                'executing_owner' => 'php-executor',
                'execution_lease_id' => $leaseId,
                'lease_expires_at' => $leaseExpires,
                'executed_at' => date('Y-m-d H:i:s'),
                'version' => ((int) $approvedRow['version']) + 1,
            ]);
        if (! $claimed) {
            $this->db->transRollback();
            return ['status' => 'already_executing'];
        }
        $this->commitOrFail();

        $payload = json_decode(
            (string) $approvedRow['payload_json'],
            true
        );
        if (! is_array($payload)) {
            $this->markFailure(
                $actionId,
                $userId,
                (int) $approvedRow['version'] + 1,
                'invalid_immutable_payload'
            );
            return ['status' => 'failed'];
        }

        $operationKey = hash(
            'sha256',
            $approvedRow['action_type'] . ':' . $actionId
        );
        $providerKey = 'pending-' . $actionId . '-' . substr(
            hash(
                'sha256',
                $approvedRow['idempotency_key']
            ),
            0,
            32
        );
        $payloadHash = hash(
            'sha256',
            json_encode($payload, JSON_UNESCAPED_SLASHES)
        );

        $this->operationModel->insert([
            'pending_action_id' => $actionId,
            'operation_key' => substr($operationKey, 0, 64),
            'provider' => 'mediassist',
            'provider_idempotency_key' => $providerKey,
            'request_payload_hash' => $payloadHash,
            'status' => 'EXECUTING',
            'attempt_count' => 1,
            'started_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            if ($approvedRow['action_type'] === 'create_booking_request') {
                $outcome = $this->slotHoldService->createHoldAndPayment(
                    $userId,
                    [
                        'availability_slot_id' =>
                            (int) $payload['availability_slot_id'],
                        'consultation_mode' =>
                            $payload['consultation_mode'],
                        'idempotency_key' => $approvedRow['idempotency_key'],
                    ]
                );
            } else {
                $outcome = $this->cancellationService->cancel(
                    (int) $payload['appointment_id'],
                    $userId,
                    $payload['reason']
                );
            }

            $this->completeExecution(
                $actionId,
                $userId,
                $leaseId,
                (int) $approvedRow['version'] + 1,
                $payloadHash,
                $outcome
            );
            return ['status' => 'completed'];
        } catch (Throwable $exception) {
            $category = $exception instanceof DomainException
                || $exception instanceof InvalidArgumentException
                ? 'definitive_failure'
                : 'reconciliation_required';
            $this->db->transBegin();
            $operation = $this->operationModel
                ->where('pending_action_id', $actionId)
                ->first();
            if (is_array($operation)) {
                $this->operationModel->update($operation['id'], [
                    'status' => $category === 'reconciliation_required'
                        ? 'RECONCILIATION_REQUIRED'
                        : 'FAILED',
                    'result_category' => $category,
                    'completed_at' => date('Y-m-d H:i:s'),
                ]);
            }
            $this->db->table('agent_pending_actions')
                ->where('id', $actionId)
                ->where('user_id', $userId)
                ->where('execution_lease_id', $leaseId)
                ->update([
                    'status' => $category === 'reconciliation_required'
                        ? AgentPendingActionModel::REQUIRES_RECONCILIATION
                        : AgentPendingActionModel::FAILED,
                    'failure_category' => $category,
                    'failed_at' => date('Y-m-d H:i:s'),
                ]);
            $this->commitOrFail();
            return [
                'status' => $category === 'reconciliation_required'
                    ? 'reconciliation_required'
                    : 'failed',
            ];
        }
    }

    private function completeExecution(
        int $actionId,
        int $userId,
        string $leaseId,
        int $version,
        string $payloadHash,
        array $outcome
    ): void {
        $this->db->transBegin();
        $operation = $this->operationModel
            ->where('pending_action_id', $actionId)
            ->first();
        if (is_array($operation)) {
            $this->operationModel->update($operation['id'], [
                'status' => 'SUCCEEDED',
                'request_payload_hash' => $payloadHash,
                'completed_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->where('execution_lease_id', $leaseId)
            ->where('status', AgentPendingActionModel::EXECUTING)
            ->update([
                'status' => AgentPendingActionModel::COMPLETED,
                'completed_at' => date('Y-m-d H:i:s'),
                'version' => $version + 1,
            ]);
        $this->commitOrFail();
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
        $expiresAt = date(
            'Y-m-d H:i:s',
            time() + self::TTL_SECONDS
        );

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
            throw new AgentToolException(
                AgentToolException::TOOL_FAILURE
            );
        }

        $row = $this->actionModel->find($id);
        try {
            $this->auditLogService->record(
                $userId,
                'agent.pending_action.created',
                'agent_pending_action',
                $id,
                metadata: [
                    'action_type' => $actionType,
                    'outcome' => 'created',
                ]
            );
        } catch (Throwable) {
            $this->actionModel->delete($id);
            throw new AgentToolException(
                AgentToolException::AUDIT_FAILURE
            );
        }
        return $this->publicAction($row);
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
        $user = (new UserModel())->findPublicById($userId);
        if (! is_array($user) || ($user['status'] ?? null) !== 'active') {
            throw new AgentToolException(
                AgentToolException::AUTHORIZATION_DENIED
            );
        }
    }

    private function ownedPendingRow(
        int $userId,
        int $actionId
    ): ?array {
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
            return null;
        }
        return $row;
    }

    private function expireOwnedPending(int $userId): void
    {
        $rows = $this->actionModel
            ->where('user_id', $userId)
            ->where('status', AgentPendingActionModel::PENDING_APPROVAL)
            ->findAll();
        foreach ($rows as $row) {
            if (
                (new \DateTimeImmutable($row['expires_at']))
                    <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
            ) {
                $this->expireAction($row);
            }
        }
    }

    private function expireAction(array $row): void
    {
        $this->db->table('agent_pending_actions')
            ->where('id', (int) $row['id'])
            ->where('user_id', (int) $row['user_id'])
            ->where('status', AgentPendingActionModel::PENDING_APPROVAL)
            ->update([
                'status' => AgentPendingActionModel::EXPIRED,
                'version' => ((int) $row['version']) + 1,
            ]);
    }

    private function markFailure(
        int $actionId,
        int $userId,
        int $version,
        string $category
    ): void {
        $this->db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->where('user_id', $userId)
            ->update([
                'status' => AgentPendingActionModel::FAILED,
                'failure_category' => $category,
                'failed_at' => date('Y-m-d H:i:s'),
                'version' => $version,
            ]);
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
        $payload = json_decode((string) $row['payload_json'], true);
        $payload = is_array($payload) ? $payload : [];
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
        if (! $this->db->transCommit()) {
            $this->db->transRollback();
            throw new RuntimeException(
                'Unable to commit pending-action state.'
            );
        }
    }
}
