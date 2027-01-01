<?php

namespace App\Services;

use App\Models\KnowledgeAuditEventModel;
use App\Models\KnowledgeDocumentModel;
use App\Models\KnowledgeIngestionJobModel;
use App\Models\KnowledgeIngestionOutboxModel;
use App\Models\KnowledgeStorageOperationModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;
use Throwable;

class KnowledgeStorageReconciliationService
{
    private const CLAIMED_STATUS = 'promoting';
    private const RECOVERY_LEASE_SECONDS = 900;

    private BaseConnection $db;
    private PrivateKnowledgeStorageService $storageService;

    public function __construct(
        ?BaseConnection $db = null,
        ?PrivateKnowledgeStorageService $storageService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->storageService = $storageService
            ?? new PrivateKnowledgeStorageService();
    }

    public function reconcile(int $limit): array
    {
        $result = [
            'processed' => 0,
            'recovered' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        $operations = $this->findEligibleOperations($limit);

        foreach ($operations as $operation) {
            $result['processed']++;

            try {
                $claim = $this->claimOperation($operation);

                if (! $claim['claimed']) {
                    $result['skipped']++;
                    continue;
                }

                $outcome = $this->reconcileClaimedOperation(
                    $claim['operation']
                );

                if ($outcome['recovered']) {
                    $result['recovered']++;
                } else {
                    $result['skipped']++;
                }
            } catch (Throwable $exception) {
                $result['failed']++;
                $this->recordBestEffortFailure(
                    (int) ($operation['id'] ?? 0),
                    'RECOVERY_FAILED'
                );

                log_message(
                    'warning',
                    'Knowledge storage reconciliation failed: operation_id={operation_id}, code={code}',
                    [
                        'operation_id' => $operation['operation_id'] ?? '',
                        'code' => 'RECOVERY_FAILED',
                    ]
                );
            }
        }

        return $result;
    }

    private function findEligibleOperations(int $limit): array
    {
        $cutoff = date(
            'Y-m-d H:i:s',
            time() - self::RECOVERY_LEASE_SECONDS
        );

        return $this->db->table('knowledge_storage_operations')
            ->groupStart()
            ->whereIn('status', [
                KnowledgeStorageOperationModel::STATUS_PENDING_PROMOTION,
                KnowledgeStorageOperationModel::STATUS_FAILED,
                KnowledgeStorageOperationModel::STATUS_PROMOTED,
            ])
            ->orGroupStart()
            ->where(
                'status',
                KnowledgeStorageOperationModel::STATUS_PROMOTING
            )
            ->where('updated_at <=', $cutoff)
            ->groupEnd()
            ->groupEnd()
            ->where(
                'operation_type',
                KnowledgeStorageOperationModel::OPERATION_PROMOTE_ORIGINAL
            )
            ->orderBy(
                "CASE WHEN status IN ('pending_promotion', 'failed', 'promoting') THEN 0 ELSE 1 END",
                'ASC',
                false
            )
            ->orderBy('updated_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    private function claimOperation(array $operation): array
    {
        $operationId = (int) $operation['id'];
        $currentStatus = (string) $operation['status'];
        $currentFencingVersion = (int) $operation['fencing_version'];
        $attemptCount = (int) $operation['attempt_count'];
        $maxAttempts = (int) $operation['max_attempts'];

        if (
            $currentStatus
            === KnowledgeStorageOperationModel::STATUS_PROMOTED
        ) {
            return [
                'claimed' => false,
                'operation' => $operation,
            ];
        }

        if ($attemptCount >= $maxAttempts) {
            $this->recordBestEffortFailure(
                $operationId,
                'RETRY_LIMIT_EXCEEDED'
            );

            return [
                'claimed' => false,
                'operation' => $operation,
            ];
        }

        $now = date('Y-m-d H:i:s');
        $builder = $this->db->table('knowledge_storage_operations')
            ->where('id', $operationId)
            ->where('status', $currentStatus)
            ->where('fencing_version', $currentFencingVersion)
            ->where('attempt_count', $attemptCount);

        if ($currentStatus === KnowledgeStorageOperationModel::STATUS_PROMOTING) {
            $builder->where(
                'updated_at <=',
                date(
                    'Y-m-d H:i:s',
                    time() - self::RECOVERY_LEASE_SECONDS
                )
            );
        }

        $updated = $builder->update([
            'status' => self::CLAIMED_STATUS,
            'attempt_count' => $attemptCount + 1,
            'fencing_version' => $currentFencingVersion + 1,
            'last_error_code' => null,
            'updated_at' => $now,
        ]);

        if ($updated === false || $this->db->affectedRows() !== 1) {
            return [
                'claimed' => false,
                'operation' => $operation,
            ];
        }

        $operation['status'] = self::CLAIMED_STATUS;
        $operation['attempt_count'] = $attemptCount + 1;
        $operation['fencing_version'] = $currentFencingVersion + 1;
        $operation['updated_at'] = $now;

        return [
            'claimed' => true,
            'operation' => $operation,
        ];
    }

    private function reconcileClaimedOperation(array $operation): array
    {
        $operationDbId = (int) $operation['id'];
        $operationId = (string) $operation['operation_id'];
        $quarantineKey = (string) $operation['quarantine_storage_key'];
        $finalKey = (string) $operation['final_storage_key'];
        $expectedHash = (string) $operation['expected_sha256'];

        $promotion = $this->storageService->promote(
            $quarantineKey,
            $finalKey,
            $expectedHash
        );

        if (! ($promotion['success'] ?? false)) {
            $this->markFailed(
                $operation,
                'STORAGE_RECOVERY_FAILED'
            );

            return [
                'recovered' => false,
                'failed' => true,
            ];
        }

        if (
            ! $this->storageService->verifyExistingFileHash(
                $finalKey,
                $expectedHash
            )
        ) {
            $this->markFailed(
                $operation,
                'FINAL_HASH_MISMATCH'
            );

            return [
                'recovered' => false,
                'failed' => true,
            ];
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin storage reconciliation transaction.'
            );
        }

        try {
            $locked = $this->db->table('knowledge_storage_operations')
                ->where('id', $operationDbId)
                ->where('operation_id', $operationId)
                ->where('fencing_version', (int) $operation['fencing_version'])
                ->get()
                ->getRowArray();

            if (
                $locked === null
                || ($locked['status'] ?? null) !== self::CLAIMED_STATUS
            ) {
                throw new RuntimeException(
                    'Storage reconciliation claim was lost.'
                );
            }

            $jobId = $this->ensureIngestionJob($operation);
            $this->ensureOutboxEvent($operation, $jobId);
            $this->ensureCompletionAudit($operation, $jobId);
            $this->markDocumentReady($operation);

            $updated = $this->db->table('knowledge_storage_operations')
                ->where('id', $operationDbId)
                ->where('operation_id', $operationId)
                ->where('fencing_version', (int) $operation['fencing_version'])
                ->where('status', self::CLAIMED_STATUS)
                ->update([
                    'status' => KnowledgeStorageOperationModel::STATUS_PROMOTED,
                    'last_error_code' => null,
                    'completed_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to finalize storage reconciliation.'
                );
            }

            if ($this->db->transStatus() === false) {
                throw new RuntimeException(
                    'Storage reconciliation transaction failed.'
                );
            }

            if (! $this->db->transCommit()) {
                throw new RuntimeException(
                    'Unable to commit storage reconciliation.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        return [
            'recovered' => true,
            'failed' => false,
        ];
    }

    private function ensureIngestionJob(array $operation): int
    {
        $operationId = (string) $operation['operation_id'];
        $existing = (new KnowledgeIngestionJobModel())
            ->where('operation_id', $operationId)
            ->where('job_type', 'INGEST_DOCUMENT')
            ->first();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $now = date('Y-m-d H:i:s');
        $model = new KnowledgeIngestionJobModel();
        $inserted = $model->insert([
            'stable_id' => $this->uuid(),
            'document_id' => (int) $operation['document_id'],
            'document_version_id' => (int) $operation['document_version_id'],
            'target_generation_id' => null,
            'operation_id' => $operationId,
            'job_type' => 'INGEST_DOCUMENT',
            'status' => 'QUEUED',
            'attempt_count' => 0,
            'max_attempts' => 5,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to create reconciled ingestion job.'
            );
        }

        return (int) $model->getInsertID();
    }

    private function ensureOutboxEvent(
        array $operation,
        int $jobId
    ): void {
        $existing = (new KnowledgeIngestionOutboxModel())
            ->where('job_id', $jobId)
            ->where('event_type', 'INGESTION_REQUESTED')
            ->first();

        if ($existing !== null) {
            return;
        }

        $documentId = (int) $operation['document_id'];
        $documentVersionId = (int) $operation['document_version_id'];
        $operationId = (string) $operation['operation_id'];
        $payload = json_encode([
            'operation_id' => $operationId,
            'job_id' => $jobId,
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
        ], JSON_UNESCAPED_SLASHES);

        if (! is_string($payload)) {
            throw new RuntimeException(
                'Unable to create reconciled outbox payload.'
            );
        }

        $model = new KnowledgeIngestionOutboxModel();
        $inserted = $model->insert([
            'event_id' => $this->uuid(),
            'event_type' => 'INGESTION_REQUESTED',
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
            'job_id' => $jobId,
            'payload_hash' => hash('sha256', $payload),
            'payload' => $payload,
            'delivery_status' => 'PENDING',
            'attempt_count' => 0,
            'available_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to create reconciled outbox event.'
            );
        }
    }

    private function ensureCompletionAudit(
        array $operation,
        int $jobId
    ): void {
        $operationId = (string) $operation['operation_id'];
        $existing = (new KnowledgeAuditEventModel())
            ->where('operation_id', $operationId)
            ->where('event_type', 'KNOWLEDGE_DOCUMENT_UPLOAD_COMPLETED')
            ->first();

        if ($existing !== null) {
            return;
        }

        $model = new KnowledgeAuditEventModel();
        $inserted = $model->insert([
            'event_id' => $this->uuid(),
            'event_type' => 'KNOWLEDGE_DOCUMENT_UPLOAD_COMPLETED',
            'actor_type' => 'USER',
            'actor_user_id' => null,
            'document_id' => (int) $operation['document_id'],
            'document_version_id' => (int) $operation['document_version_id'],
            'job_id' => $jobId,
            'generation_id' => null,
            'operation_id' => $operationId,
            'correlation_id' => $operationId,
            'previous_state' => 'UPLOADED',
            'new_state' => 'READY_FOR_INGESTION',
            'sequence_number' => null,
            'fencing_version' => (int) $operation['fencing_version'],
            'metadata' => json_encode([
                'recovered' => true,
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => 'SUCCESS',
            'failure_code' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to create reconciled completion audit.'
            );
        }
    }

    private function markDocumentReady(array $operation): void
    {
        $updated = (new KnowledgeDocumentModel())->update(
            (int) $operation['document_id'],
            [
                'status' => 'READY_FOR_INGESTION',
                'updated_by' => null,
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to mark reconciled document ready.'
            );
        }
    }

    private function markFailed(array $operation, string $failureCode): void
    {
        $operationDbId = (int) $operation['id'];
        $fencingVersion = (int) $operation['fencing_version'];

        $this->db->table('knowledge_storage_operations')
            ->where('id', $operationDbId)
            ->where('fencing_version', $fencingVersion)
            ->where('status', self::CLAIMED_STATUS)
            ->update([
                'status' => KnowledgeStorageOperationModel::STATUS_FAILED,
                'last_error_code' => $failureCode,
                'completed_at' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        $this->recordRecoveryAudit(
            $operation,
            $failureCode
        );
    }

    private function recordBestEffortFailure(
        int $operationDbId,
        string $failureCode
    ): void {
        if ($operationDbId <= 0) {
            return;
        }

        try {
            $this->db->table('knowledge_storage_operations')
                ->where('id', $operationDbId)
                ->update([
                    'last_error_code' => $failureCode,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        } catch (Throwable) {
            // Recovery must continue with other operations.
        }
    }

    private function recordRecoveryAudit(
        array $operation,
        string $failureCode
    ): void {
        try {
            $operationId = (string) $operation['operation_id'];
            $existing = (new KnowledgeAuditEventModel())
                ->where('operation_id', $operationId)
                ->where(
                    'event_type',
                    'KNOWLEDGE_DOCUMENT_STORAGE_RECOVERY_FAILED'
                )
                ->where('failure_code', $failureCode)
                ->first();

            if ($existing !== null) {
                return;
            }

            $model = new KnowledgeAuditEventModel();
            $model->insert([
                'event_id' => $this->uuid(),
                'event_type' => 'KNOWLEDGE_DOCUMENT_STORAGE_RECOVERY_FAILED',
                'actor_type' => 'SYSTEM',
                'actor_user_id' => null,
                'document_id' => (int) $operation['document_id'],
                'document_version_id' => (int) $operation['document_version_id'],
                'job_id' => null,
                'generation_id' => null,
                'operation_id' => $operationId,
                'correlation_id' => $operationId,
                'previous_state' => self::CLAIMED_STATUS,
                'new_state' => KnowledgeStorageOperationModel::STATUS_FAILED,
                'sequence_number' => null,
                'fencing_version' => (int) $operation['fencing_version'],
                'metadata' => json_encode([], JSON_UNESCAPED_SLASHES),
                'outcome' => 'FAILURE',
                'failure_code' => $failureCode,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
            // Recovery must continue with other operations.
        }
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        $hex = bin2hex($bytes);

        return substr($hex, 0, 8)
            . '-'
            . substr($hex, 8, 4)
            . '-'
            . substr($hex, 12, 4)
            . '-'
            . substr($hex, 16, 4)
            . '-'
            . substr($hex, 20, 12);
    }
}
