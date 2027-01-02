<?php

namespace App\Services;

use App\Models\KnowledgeAuditEventModel;
use App\Models\KnowledgeIndexGenerationModel;
use App\Models\KnowledgeIngestionOutboxModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KnowledgeIndexingResultService
{
    private const CONTRACT_VERSION = '5f-p6a-v1';

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function process(
        array $result,
        array $delegatedContext,
        string $delegatedOperationId
    ): array
    {
        $this->validateContract($result);
        $this->validateDelegatedContext(
            $result,
            $delegatedContext,
            $delegatedOperationId
        );

        $operationId = (string) $result['operation_id'];
        $correlationId = (string) $result['correlation_id'];
        $generationStableId = (string) $result['generation_id'];
        $documentId = (int) $result['document_id'];
        $documentVersionId = (int) $result['document_version_id'];

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin indexing result processing.'
            );
        }

        try {
            $jobRows = $this->db->query(
                'SELECT * FROM knowledge_ingestion_jobs
                 WHERE operation_id = ? AND document_id = ? AND document_version_id = ?
                 LIMIT 1 FOR UPDATE',
                [$operationId, $documentId, $documentVersionId]
            )->getResultArray();
            $job = $jobRows[0] ?? null;

            if ($job === null) {
                throw new InvalidArgumentException(
                    'Indexing operation was not found.'
                );
            }

            $generationRows = $this->db->query(
                'SELECT * FROM knowledge_index_generations
                 WHERE stable_id = ? LIMIT 1 FOR UPDATE',
                [$generationStableId]
            )->getResultArray();
            $generation = $generationRows[0] ?? null;

            if ($generation === null
                || (int) ($job['target_generation_id'] ?? 0)
                !== (int) $generation['id']
            ) {
                throw new InvalidArgumentException(
                    'Generation/operation mismatch.'
                );
            }

            $outboxEventId = (string) $result['outbox_event_id'];
            $claimOwner = (string) $result['claim_owner'];
            $fencingToken = (int) $result['fencing_token'];
            $claimAttempt = (int) $result['claim_attempt'];

            $outboxRows = $this->db->query(
                'SELECT * FROM knowledge_ingestion_outbox
                 WHERE event_id = ? AND job_id = ? FOR UPDATE',
                [$outboxEventId, (int) $job['id']]
            )->getResultArray();
            $outbox = $outboxRows[0] ?? null;

            if ($outbox === null
                || (int) $outbox['document_id'] !== (int) $job['document_id']
                || (int) $outbox['document_version_id']
                !== (int) $job['document_version_id']
            ) {
                throw new InvalidArgumentException(
                    'Outbox operation identity mismatch.'
                );
            }

            $claim = [
                'outbox_event_id' => $outboxEventId,
                'claim_owner' => $claimOwner,
                'fencing_token' => $fencingToken,
                'claim_attempt' => $claimAttempt,
            ];
            $attemptService = new KnowledgeIndexingExecutionAttemptService(
                $this->db
            );
            $executionAttempt = $attemptService->lockForAcceptedResult(
                (int) $outbox['id'],
                (int) $job['id'],
                $correlationId,
                $claim
            );

            $existingResult = $this->db->table('knowledge_audit_events')
                ->where('operation_id', $operationId)
                ->whereIn('event_type', [
                    'KNOWLEDGE_INDEXING_RESULT_ACCEPTED',
                    'KNOWLEDGE_INDEXING_RESULT_FAILED',
                ])
                ->orderBy('id', 'DESC')
                ->get()
                ->getRowArray();
            if ($existingResult !== null) {
                $stored = json_decode(
                    (string) ($existingResult['metadata'] ?? '{}'),
                    true
                );
                $stored = is_array($stored) ? $stored : [];
                $incomingFingerprint = hash(
                    'sha256',
                    json_encode($result, JSON_UNESCAPED_SLASHES)
                );
                $storedFingerprint = (string) (
                    $stored['result_fingerprint'] ?? ''
                );

                if (
                    $storedFingerprint === ''
                    || $storedFingerprint !== $incomingFingerprint
                    || (
                        isset($stored['execution_attempt_uuid'])
                        && (
                            $executionAttempt === null
                            || (string) $stored['execution_attempt_uuid']
                                !== (string) $executionAttempt[
                                    'execution_attempt_uuid'
                                ]
                        )
                    )
                ) {
                    throw new InvalidArgumentException(
                        'Conflicting indexing result replay.'
                    );
                }

                if (! $this->db->transCommit()) {
                    throw new RuntimeException(
                        'Unable to commit duplicate indexing result.'
                    );
                }
                return [
                    'status' => 'duplicate',
                    'operation_id' => $operationId,
                    'correlation_id' => $correlationId,
                    'generation_id' => $generationStableId,
                ];
            }

            if (
                $executionAttempt === null
                || (int) ($executionAttempt['active_job_id'] ?? 0)
                    !== (int) $job['id']
                || ! KnowledgeIndexingExecutionAttemptService::canAcceptResultState(
                    (string) $executionAttempt['execution_state']
                )
            ) {
                throw new InvalidArgumentException(
                    'No unresolved execution attempt matches the result claim.'
                );
            }

            $nowRow = $this->db->query(
                'SELECT CURRENT_TIMESTAMP AS now'
            )->getRowArray();
            $databaseNow = (string) ($nowRow['now'] ?? date('Y-m-d H:i:s'));

            if ((string) $outbox['delivery_status']
                !== KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
                || (string) $outbox['lease_owner'] !== $claimOwner
                || (int) $outbox['fencing_token'] !== $fencingToken
                || (int) $outbox['attempt_count'] !== $claimAttempt
                || (string) ($outbox['lease_expires_at'] ?? '')
                <= $databaseNow
            ) {
                throw new InvalidArgumentException(
                    'Indexing result claim is expired or stale.'
                );
            }

            $conflict = $this->db->table('knowledge_audit_events')
                ->where('operation_id', $operationId)
                ->where('event_type', 'KNOWLEDGE_INDEXING_RESULT_CONFLICT')
                ->get()
                ->getRowArray();

            if ($conflict !== null) {
                throw new InvalidArgumentException(
                    'Indexing result conflict already exists.'
                );
            }

            $this->validateAuthoritativeResult(
                $result,
                $job,
                $generation
            );

            $published = $this->db->table('knowledge_ingestion_outbox')
                ->where('id', (int) $outbox['id'])
                ->where('event_id', $outboxEventId)
                ->where('job_id', (int) $job['id'])
                ->where('delivery_status', KnowledgeIngestionOutboxModel::STATUS_DISPATCHING)
                ->where('lease_owner', $claimOwner)
                ->where('fencing_token', $fencingToken)
                ->update([
                    'delivery_status' => KnowledgeIngestionOutboxModel::STATUS_PUBLISHED,
                    'lease_owner' => null,
                    'lease_expires_at' => null,
                    'published_at' => $databaseNow,
                    'next_attempt_at' => null,
                ]);

            if ($published === false
                || $this->db->affectedRows() !== 1
            ) {
                throw new InvalidArgumentException(
                    'Outbox claim changed during result processing.'
                );
            }

            $status = (string) $result['overall_status'];
            $jobStatus = $status === 'completed'
                ? 'INDEXED'
                : 'FAILED';
            $completedAt = (string) $result['completed_at'];
            if (strtotime($completedAt) === false) {
                throw new InvalidArgumentException(
                    'Indexing completion timestamp is invalid.'
                );
            }
            $now = date('Y-m-d H:i:s', strtotime($completedAt));

            $jobUpdated = $this->db->table('knowledge_ingestion_jobs')
                ->where('id', (int) $job['id'])
                ->update([
                    'status' => $jobStatus,
                    'attempt_count' => (int) $job['attempt_count'],
                    'completed_at' => $now,
                    'last_error_code' => $status === 'completed'
                        ? null
                        : 'INDEXING_RESULT_FAILED',
                    'last_error_details' => $status === 'completed'
                        ? null
                        : json_encode(
                            $result['failure_information'],
                            JSON_UNESCAPED_SLASHES
                        ),
                ]);

            if ($jobUpdated === false) {
                throw new RuntimeException(
                    'Unable to record indexing job result.'
                );
            }

            $acceptedAttempt = $attemptService->acceptResultWithinTransaction(
                $executionAttempt,
                $result,
                $job,
                $status === 'completed'
                    ? KnowledgeIndexingExecutionAttemptService::STATE_COMPLETED
                    : KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_ACCEPTED
            );
            $this->appendAuditEvent(
                $result,
                $job,
                $generation,
                $acceptedAttempt,
                $status === 'completed'
                    ? 'KNOWLEDGE_INDEXING_RESULT_ACCEPTED'
                    : 'KNOWLEDGE_INDEXING_RESULT_FAILED',
                $status === 'completed'
                    ? 'SUCCESS'
                    : 'FAILURE'
            );

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit indexing result.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return [
            'status' => 'accepted',
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'generation_id' => $generationStableId,
            'indexing_status' => $result['overall_status'],
        ];
    }

    public function recordRejectedResult(
        array $result,
        string $reason
    ): void {
        $operationId = (string) ($result['operation_id'] ?? '');
        $correlationId = (string) ($result['correlation_id'] ?? '');

        $job = null;
        $generation = null;
        if ($operationId !== '') {
            $job = $this->db->table('knowledge_ingestion_jobs')
                ->where('operation_id', $operationId)
                ->get()
                ->getRowArray();
        }
        if ($job !== null
            && (int) ($job['target_generation_id'] ?? 0) > 0
        ) {
            $generation = (new KnowledgeIndexGenerationModel())
                ->find((int) $job['target_generation_id']);
        }

        $inserted = (new KnowledgeAuditEventModel())->insert([
            'event_id' => $this->uuid(),
            'event_type' => 'KNOWLEDGE_INDEXING_RESULT_REJECTED',
            'actor_type' => 'SYSTEM',
            'actor_user_id' => null,
            'document_id' => $job === null
                ? null
                : (int) $job['document_id'],
            'document_version_id' => $job === null
                ? null
                : (int) $job['document_version_id'],
            'job_id' => $job === null
                ? null
                : (int) $job['id'],
            'generation_id' => $generation === null
                ? null
                : (int) $generation['id'],
            'operation_id' => $operationId !== ''
                ? $operationId
                : null,
            'correlation_id' => $correlationId !== ''
                ? $correlationId
                : null,
            'previous_state' => $job === null
                ? null
                : (string) $job['status'],
            'new_state' => 'REJECTED',
            'metadata' => json_encode([
                'reason' => substr($reason, 0, 100),
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => 'FAILURE',
            'failure_code' => 'INDEXING_RESULT_REJECTED',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append rejected indexing result audit.'
            );
        }
    }

    private function validateContract(array $result): void
    {
        $required = [
            'contract_version',
            'operation_id',
            'correlation_id',
            'outbox_event_id',
            'claim_owner',
            'fencing_token',
            'claim_attempt',
            'organization_id',
            'generation_id',
            'collection_name',
            'document_id',
            'document_version_id',
            'expected_content_hash',
            'expected_chunk_count',
            'indexed_vector_count',
            'failed_chunk_count',
            'embedding_model',
            'embedding_config_fingerprint',
            'chunker_config_fingerprint',
            'vector_config_fingerprint',
            'qdrant_verification_status',
            'qdrant_verification_details',
            'overall_status',
            'completed_at',
            'indexing_duration_ms',
            'failure_information',
        ];

        foreach ($required as $field) {
            if (! array_key_exists($field, $result)) {
                throw new InvalidArgumentException(
                    'Indexing result contract is incomplete.'
                );
            }
        }

        if (($result['contract_version'] ?? null)
            !== self::CONTRACT_VERSION
        ) {
            throw new InvalidArgumentException(
                'Unsupported indexing result contract.'
            );
        }

        if (! is_string($result['operation_id'])
            || $result['operation_id'] === ''
            || ! is_string($result['correlation_id'])
            || $result['correlation_id'] === ''
            || ! is_string($result['outbox_event_id'])
            || $result['outbox_event_id'] === ''
            || ! is_string($result['claim_owner'])
            || $result['claim_owner'] === ''
            || ! is_int($result['fencing_token'])
            || $result['fencing_token'] < 1
            || ! is_int($result['claim_attempt'])
            || $result['claim_attempt'] < 1
        ) {
            throw new InvalidArgumentException(
                'Indexing operation identity is invalid.'
            );
        }

        if (! is_numeric($result['document_id'])
            || ! is_numeric($result['document_version_id'])
            || ! is_int($result['expected_chunk_count'])
            || ! is_int($result['indexed_vector_count'])
            || ! is_int($result['failed_chunk_count'])
            || ! is_int($result['indexing_duration_ms'])
        ) {
            throw new InvalidArgumentException(
                'Indexing result types are invalid.'
            );
        }

        if (! is_array($result['qdrant_verification_details'])
            || ! is_array($result['failure_information'])
        ) {
            throw new InvalidArgumentException(
                'Indexing result details are invalid.'
            );
        }

        if (! in_array(
            (string) $result['overall_status'],
            ['completed', 'failed'],
            true
        )) {
            throw new InvalidArgumentException(
                'Indexing result status is invalid.'
            );
        }
    }

    private function validateDelegatedContext(
        array $result,
        array $context,
        string $delegatedOperationId
    ): void {
        $stringBindings = [
            'organization_id' => 'organization_id',
            'generation_id' => 'generation_id',
            'collection_name' => 'collection_name',
            'document_id' => 'document_id',
            'document_version_id' => 'document_version_id',
            'operation_id' => 'operation_id',
            'correlation_id' => 'correlation_id',
            'expected_sha256' => 'expected_content_hash',
            'embedding_config_fingerprint' => (
                'embedding_config_fingerprint'
            ),
            'chunker_config_fingerprint' => (
                'chunker_config_fingerprint'
            ),
            'vector_config_fingerprint' => 'vector_config_fingerprint',
        ];

        if (
            $delegatedOperationId === ''
            || $delegatedOperationId !== (string) $result['operation_id']
        ) {
            throw new InvalidArgumentException(
                'Delegated operation identity does not match the result.'
            );
        }

        foreach ($stringBindings as $contextField => $resultField) {
            if (
                ! is_string($context[$contextField] ?? null)
                || (string) $context[$contextField]
                    !== (string) $result[$resultField]
            ) {
                throw new InvalidArgumentException(
                    'Delegated token context does not match the result.'
                );
            }
        }

        foreach ([
            'outbox_event_id',
            'claim_owner',
        ] as $field) {
            if (
                ! is_string($context[$field] ?? null)
                || $context[$field] !== $result[$field]
            ) {
                throw new InvalidArgumentException(
                    'Delegated P2 claim context does not match the result.'
                );
            }
        }

        foreach (['fencing_token', 'claim_attempt'] as $field) {
            if (
                ! is_int($context[$field] ?? null)
                || $context[$field] !== $result[$field]
            ) {
                throw new InvalidArgumentException(
                    'Delegated P2 claim context does not match the result.'
                );
            }
        }
    }

    private function validateAuthoritativeResult(
        array $result,
        array $job,
        array $generation
    ): void {
        $organizationId = (string) env(
            'RAG_INTERNAL_ORGANIZATION_ID',
            'mediassist'
        );

        if ((string) $result['organization_id'] !== $organizationId
            || (string) $result['generation_id']
            !== (string) $generation['stable_id']
            || (string) $result['collection_name']
            !== (string) $generation['collection_id']
            || (int) $result['document_id'] !== (int) $job['document_id']
            || (int) $result['document_version_id']
            !== (int) $job['document_version_id']
        ) {
            throw new InvalidArgumentException(
                'Indexing result identity mismatch.'
            );
        }

        $version = $this->db->table('knowledge_document_versions')
            ->where('id', (int) $job['document_version_id'])
            ->where('document_id', (int) $job['document_id'])
            ->get()
            ->getRowArray();

        if ($version === null
            || strtolower((string) $result['expected_content_hash'])
            !== strtolower((string) $version['sha256'])
        ) {
            throw new InvalidArgumentException(
                'Document content hash mismatch.'
            );
        }

        if ((string) $result['embedding_config_fingerprint']
            !== (string) $generation['index_config_fingerprint']
            || (string) $result['chunker_config_fingerprint']
            !== (string) $generation['chunk_config_fingerprint']
        ) {
            throw new InvalidArgumentException(
                'Configuration fingerprint mismatch.'
            );
        }

        $vectorFingerprint = hash(
            'sha256',
            implode('|', [
                'google-gemini',
                (string) $generation['embedding_model'],
                (string) $generation['embedding_dimension'],
                'COSINE',
                (string) $generation['index_config_fingerprint'],
            ])
        );
        if ((string) $result['vector_config_fingerprint']
            !== $vectorFingerprint
        ) {
            throw new InvalidArgumentException(
                'Vector configuration fingerprint mismatch.'
            );
        }

        $status = (string) $result['overall_status'];
        $expectedChunks = (int) $result['expected_chunk_count'];
        $successfulVectors = (int) $result['indexed_vector_count'];
        $failedChunks = (int) $result['failed_chunk_count'];

        if ($expectedChunks < 1
            || $successfulVectors < 0
            || $failedChunks < 0
            || $successfulVectors + $failedChunks !== $expectedChunks
        ) {
            throw new InvalidArgumentException(
                'Indexing vector counts are inconsistent.'
            );
        }

        if (($result['qdrant_verification_status'] ?? null)
            !== 'verified'
            || ($status === 'completed'
                && ($failedChunks !== 0
                    || $successfulVectors !== $expectedChunks))
        ) {
            throw new InvalidArgumentException(
                'Qdrant verification is incomplete.'
            );
        }
    }

    private function appendAuditEvent(
        array $result,
        array $job,
        array $generation,
        array $executionAttempt,
        string $eventType,
        string $outcome
    ): void {
        $inserted = $this->db->table('knowledge_audit_events')->insert([
            'event_id' => $this->uuid(),
            'event_type' => $eventType,
            'actor_type' => 'SYSTEM',
            'actor_user_id' => null,
            'document_id' => (int) $job['document_id'],
            'document_version_id' => (int) $job['document_version_id'],
            'job_id' => (int) $job['id'],
            'generation_id' => (int) $generation['id'],
            'operation_id' => (string) $result['operation_id'],
            'correlation_id' => (string) $result['correlation_id'],
            'previous_state' => (string) $job['status'],
            'new_state' => (string) $result['overall_status'],
            'sequence_number' => (int) $result['claim_attempt'],
            'fencing_version' => (int) $result['fencing_token'],
            'metadata' => json_encode([
                'contract_version' => self::CONTRACT_VERSION,
                'execution_attempt_uuid' => (
                    $executionAttempt['execution_attempt_uuid']
                ),
                'outbox_event_id' => $result['outbox_event_id'],
                'claim_owner' => $result['claim_owner'],
                'fencing_token' => $result['fencing_token'],
                'claim_attempt' => $result['claim_attempt'],
                'result_fingerprint' => hash(
                    'sha256',
                    json_encode(
                        $result,
                        JSON_UNESCAPED_SLASHES
                    )
                ),
                'collection_name' => $result['collection_name'],
                'expected_chunk_count' => $result['expected_chunk_count'],
                'indexed_vector_count' => $result['indexed_vector_count'],
                'failed_chunk_count' => $result['failed_chunk_count'],
                'qdrant_verification_status' => $result['qdrant_verification_status'],
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => $outcome,
            'failure_code' => $outcome === 'SUCCESS'
                ? null
                : 'INDEXING_RESULT_FAILED',
            'created_at' => $this->databaseNow(),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append indexing result audit.'
            );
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

    private function databaseNow(): string
    {
        $row = $this->db->query(
            'SELECT CURRENT_TIMESTAMP AS now'
        )->getRowArray();

        return (string) ($row['now'] ?? date('Y-m-d H:i:s'));
    }
}
