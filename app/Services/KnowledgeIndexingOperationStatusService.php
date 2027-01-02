<?php

namespace App\Services;

use App\Models\KnowledgeAuditEventModel;
use App\Models\KnowledgeIndexGenerationModel;
use App\Models\KnowledgeIngestionJobModel;
use App\Models\KnowledgeIngestionOutboxModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;

class KnowledgeIndexingOperationStatusService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function getStatus(
        string $operationId,
        string $organizationId
    ): array {
        $operationId = trim($operationId);
        $configuredOrganization = (string) env(
            'RAG_INTERNAL_ORGANIZATION_ID',
            'mediassist'
        );

        if ($operationId === ''
            || $organizationId !== $configuredOrganization
        ) {
            throw new InvalidArgumentException(
                'Operation status authorization failed.'
            );
        }

        $job = (new KnowledgeIngestionJobModel())
            ->where('operation_id', $operationId)
            ->first();

        if ($job === null) {
            throw new InvalidArgumentException(
                'Indexing operation was not found.'
            );
        }

        if ((string) ($job['organization_id'] ?? '')
            !== $organizationId
        ) {
            throw new InvalidArgumentException(
                'Operation organization mismatch.'
            );
        }

        $outbox = (new KnowledgeIngestionOutboxModel())
            ->where('job_id', (int) $job['id'])
            ->first();

        $generation = null;
        if ((int) ($job['target_generation_id'] ?? 0) > 0) {
            $generation = (new KnowledgeIndexGenerationModel())
                ->find((int) $job['target_generation_id']);
        }

        $accepted = $this->db->table('knowledge_audit_events')
            ->where('operation_id', $operationId)
            ->where('event_type', 'KNOWLEDGE_INDEXING_RESULT_ACCEPTED')
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        $rejected = $this->db->table('knowledge_audit_events')
            ->where('operation_id', $operationId)
            ->whereIn('event_type', [
                'KNOWLEDGE_INDEXING_RESULT_FAILED',
                'KNOWLEDGE_INDEXING_RESULT_REJECTED',
                'KNOWLEDGE_INDEXING_RESULT_CONFLICT',
            ])
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        $executionAttempt = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )
            ->where('job_id', (int) $job['id'])
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();
        $legacyExecutionUnresolved = $outbox !== null
            && (int) ($outbox['legacy_execution_unresolved'] ?? 0) === 1
            && $accepted === null
            && (string) ($rejected['event_type'] ?? '')
                !== 'KNOWLEDGE_INDEXING_RESULT_FAILED';
        $legacyRedispatchQuarantined = $outbox !== null
            && (int) ($outbox['legacy_execution_unresolved'] ?? 0) === 1;
        $executionAttemptState = $executionAttempt === null
            ? null
            : (string) $executionAttempt['execution_state'];
        $executionAttemptUnresolved = $legacyExecutionUnresolved
            || (
                $executionAttempt !== null
                && KnowledgeIndexingExecutionAttemptService::blocksRedispatch(
                    $executionAttempt
                )
            );

        $nowRow = $this->db->query(
            'SELECT CURRENT_TIMESTAMP AS now'
        )->getRowArray();
        $databaseNow = (string) (
            $nowRow['now'] ?? date('Y-m-d H:i:s')
        );

        $outboxStatus = $outbox === null
            ? 'MISSING'
            : (string) $outbox['delivery_status'];
        $leaseExpiresAt = $outbox === null
            ? null
            : ($outbox['lease_expires_at'] ?? null);
        $leaseExpired = $outboxStatus
            === KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
            && is_string($leaseExpiresAt)
            && $leaseExpiresAt <= $databaseNow;

        $acceptedResult = $accepted === null
            ? null
            : json_decode(
                (string) ($accepted['metadata'] ?? '{}'),
                true
            );
        $acceptedResult = is_array($acceptedResult)
            ? $acceptedResult
            : null;

        $jobStatus = (string) $job['status'];
        $attemptCount = (int) $job['attempt_count'];
        $maxAttempts = (int) $job['max_attempts'];
        $retryEligible = in_array(
            $outboxStatus,
            [
                KnowledgeIngestionOutboxModel::STATUS_PENDING,
                KnowledgeIngestionOutboxModel::STATUS_RETRY_PENDING,
                KnowledgeIngestionOutboxModel::STATUS_DISPATCHING,
            ],
            true
        )
            && $attemptCount < $maxAttempts
            && $jobStatus !== 'INDEXED'
            && ! $executionAttemptUnresolved
            && ! $legacyRedispatchQuarantined;

        $overallStatus = $this->deriveOverallStatus(
            $jobStatus,
            $outboxStatus,
            $accepted !== null,
            $rejected !== null,
            $leaseExpired
        );

        $failureClass = $executionAttemptUnresolved
            ? (
                $legacyExecutionUnresolved
                    ? 'LEGACY_EXECUTION_HISTORY_UNKNOWN'
                    : (
                        (string) ($executionAttempt['failure_classification'] ?? '')
                        ?: 'EXECUTION_OUTCOME_UNRESOLVED'
                    )
            )
            : (
                $accepted === null && $rejected !== null
                    ? 'RESULT_REJECTED'
                    : (
                        $leaseExpired
                            ? 'LEASE_EXPIRED'
                            : (($outbox['last_error_class'] ?? null)
                                ? (string) $outbox['last_error_class']
                                : null)
                    )
            );

        $expectedVectorCount = $acceptedResult === null
            ? null
            : (
                isset($acceptedResult['indexed_vector_count'])
                    ? (int) $acceptedResult['indexed_vector_count']
                    : null
            );

        return [
            'contract_version' => '5f-p6d-v1',
            'operation_id' => $operationId,
            'correlation_id' => (string) (
                $job['correlation_id'] ?? ''
            ),
            'organization_id' => $organizationId,
            'generation_id' => $generation === null
                ? null
                : (string) $generation['stable_id'],
            'document_id' => (int) $job['document_id'],
            'document_version_id' => (int) $job['document_version_id'],
            'job_id' => (int) $job['id'],
            'outbox_event_id' => $outbox === null
                ? null
                : (string) $outbox['event_id'],
            'overall_status' => $overallStatus,
            'job_status' => $jobStatus,
            'outbox_status' => $outboxStatus,
            'claim_status' => $leaseExpired
                ? 'expired'
                : (
                    $outboxStatus
                    === KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
                        ? 'claimed'
                        : 'unclaimed'
                ),
            'lease_expired' => $leaseExpired,
            'lease_expires_at' => $leaseExpiresAt,
            'attempt_count' => $attemptCount,
            'max_attempts' => $maxAttempts,
            'accepted_result_status' => $accepted === null
                ? 'not_received'
                : 'accepted',
            'execution_attempt_uuid' => $executionAttempt === null
                ? null
                : (string) $executionAttempt['execution_attempt_uuid'],
            'execution_attempt_state' => $executionAttemptState,
            'execution_attempt_unresolved' => $executionAttemptUnresolved,
            'execution_attempt_blocks_redispatch' => (
                $executionAttemptUnresolved
            ),
            'execution_attempt_started_at' => $executionAttempt === null
                ? null
                : ($executionAttempt['started_at'] ?? null),
            'execution_attempt_last_heartbeat_at' => (
                $executionAttempt['heartbeat_at'] ?? null
            ),
            'execution_attempt_terminal_at' => $executionAttempt === null
                ? null
                : ($executionAttempt['terminal_at'] ?? null),
            'execution_attempt_failure_classification' => (
                $executionAttempt['failure_classification'] ?? null
            ),
            'legacy_redispatch_quarantined' => $legacyRedispatchQuarantined,
            'expected_vector_count' => (int) (
                $job['expected_chunk_count'] ?? 0
            ),
            'accepted_vector_count' => $expectedVectorCount,
            'failure_classification' => $failureClass,
            'retry_eligible' => $retryEligible,
            'last_attempt_at' => $outbox === null
                ? null
                : ($outbox['last_attempt_at'] ?? null),
            'next_retry_at' => $outbox === null
                ? null
                : ($outbox['next_attempt_at'] ?? null),
            'completed_at' => $job['completed_at'] ?? null,
        ];
    }

    private function deriveOverallStatus(
        string $jobStatus,
        string $outboxStatus,
        bool $accepted,
        bool $rejected,
        bool $leaseExpired
    ): string {
        if ($accepted) {
            return 'completed';
        }

        if ($rejected) {
            return 'failed';
        }

        if ($leaseExpired) {
            return 'lease_expired';
        }

        if ($jobStatus === 'FAILED') {
            return 'failed';
        }

        if ($outboxStatus
            === KnowledgeIngestionOutboxModel::STATUS_PERMANENT_FAILED
        ) {
            return 'terminal_failed';
        }

        if ($outboxStatus
            === KnowledgeIngestionOutboxModel::STATUS_RETRY_PENDING
        ) {
            return 'retryable_failed';
        }

        if ($outboxStatus
            === KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
        ) {
            return 'claimed_processing';
        }

        if ($outboxStatus
            === KnowledgeIngestionOutboxModel::STATUS_PUBLISHED
        ) {
            return 'result_callback_pending';
        }

        if ($jobStatus === 'PROCESSING'
            || $outboxStatus
            === KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
        ) {
            return 'processing';
        }

        return 'created_pending';
    }
}
