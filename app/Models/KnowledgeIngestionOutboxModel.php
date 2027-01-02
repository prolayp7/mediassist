<?php

namespace App\Models;

use CodeIgniter\Model;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KnowledgeIngestionOutboxModel extends Model
{
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_DISPATCHING = 'DISPATCHING';
    public const STATUS_RETRY_PENDING = 'RETRY_PENDING';
    public const STATUS_PUBLISHED = 'PUBLISHED';
    public const STATUS_FAILED = 'FAILED';
    public const STATUS_PERMANENT_FAILED = 'PERMANENT_FAILED';

    private const DEFAULT_MAX_ATTEMPTS = 5;
    private const DEFAULT_LEASE_SECONDS = 300;

    protected $table = 'knowledge_ingestion_outbox';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'event_id',
        'event_type',
        'document_id',
        'document_version_id',
        'job_id',
        'payload_hash',
        'payload',
        'delivery_status',
        'attempt_count',
        'lease_owner',
        'lease_expires_at',
        'fencing_token',
        'max_attempts',
        'available_at',
        'next_attempt_at',
        'last_attempt_at',
        'published_at',
        'last_error_code',
        'last_error_class',
        'last_error_details',
    ];
    protected $useTimestamps = false;

    public function __construct(?BaseConnection $db = null)
    {
        parent::__construct();
        $this->db = $db ?? Database::connect();
    }

    public function findClaimed(
        int $id,
        string $owner,
        int $fencingToken
    ): ?array {
        $row = $this->db->query(
            'SELECT o.*, j.operation_id, j.correlation_id,
                    j.target_generation_id
             FROM knowledge_ingestion_outbox o
             INNER JOIN knowledge_ingestion_jobs j ON j.id = o.job_id
             WHERE o.id = ?
               AND o.delivery_status = ?
               AND o.lease_owner = ?
               AND o.fencing_token = ?
             LIMIT 1',
            [$id, self::STATUS_DISPATCHING, $owner, $fencingToken]
        )->getRowArray();

        return $row;
    }

    public function findActiveClaimContext(
        string $eventId,
        string $operationId,
        string $correlationId,
        array $operationContext
    ): ?array {
        if (
            trim($eventId) === ''
            || trim($operationId) === ''
            || trim($correlationId) === ''
        ) {
            return null;
        }

        $row = $this->db->query(
            "SELECT
                o.event_id,
                o.lease_owner,
                o.fencing_token,
                o.attempt_count,
                o.document_id AS outbox_document_id,
                o.document_version_id AS outbox_document_version_id,
                j.operation_id,
                j.correlation_id,
                j.organization_id,
                j.expected_content_hash,
                j.expected_byte_length,
                j.embedding_config_fingerprint,
                j.chunker_config_fingerprint,
                j.vector_config_fingerprint,
                g.stable_id AS generation_id,
                g.collection_id,
                g.index_config_fingerprint,
                g.chunk_config_fingerprint,
                g.embedding_model,
                g.embedding_dimension,
                a.execution_attempt_uuid
             FROM knowledge_ingestion_outbox o
             INNER JOIN knowledge_ingestion_jobs j ON j.id = o.job_id
             INNER JOIN knowledge_index_generations g
                ON g.id = j.target_generation_id
             INNER JOIN knowledge_indexing_execution_attempts a
                ON a.outbox_id = o.id
               AND a.job_id = o.job_id
               AND a.correlation_id = j.correlation_id
               AND a.claim_owner = o.lease_owner
               AND a.fencing_token = o.fencing_token
               AND a.claim_attempt = o.attempt_count
               AND a.active_job_id = j.id
               AND a.execution_state = ?
             WHERE o.event_id = ?
               AND j.operation_id = ?
               AND j.correlation_id = ?
               AND o.document_id = j.document_id
               AND o.document_version_id = j.document_version_id
               AND j.status NOT IN ('INDEXED', 'FAILED')
               AND o.delivery_status = ?
               AND o.lease_owner IS NOT NULL
               AND o.lease_expires_at > CURRENT_TIMESTAMP
               AND o.legacy_execution_unresolved = 0
               AND a.credentials_issued_at IS NULL
               AND NOT EXISTS (
                 SELECT 1
                 FROM knowledge_ingestion_outbox legacy
                 WHERE legacy.job_id = o.job_id
                   AND legacy.legacy_execution_unresolved = 1
               )
             LIMIT 1",
            [
                KnowledgeIndexingExecutionAttemptService::STATE_PREPARED,
                $eventId,
                $operationId,
                $correlationId,
                self::STATUS_DISPATCHING,
            ]
        )->getRowArray();

        if ($row === null) {
            return null;
        }

        $expectedVectorFingerprint = hash(
            'sha256',
            implode('|', [
                'google-gemini',
                (string) $row['embedding_model'],
                (string) $row['embedding_dimension'],
                'COSINE',
                (string) $row['index_config_fingerprint'],
            ])
        );
        $expected = [
            'organization_id' => (string) $row['organization_id'],
            'generation_id' => (string) $row['generation_id'],
            'document_id' => (string) $row['outbox_document_id'],
            'document_version_id' => (string) (
                $row['outbox_document_version_id']
            ),
            'collection_name' => (string) $row['collection_id'],
            'expected_sha256' => strtolower(
                (string) $row['expected_content_hash']
            ),
            'expected_length' => (int) $row['expected_byte_length'],
            'embedding_config_fingerprint' => (string) (
                $row['embedding_config_fingerprint']
            ),
            'chunker_config_fingerprint' => (string) (
                $row['chunker_config_fingerprint']
            ),
            'vector_config_fingerprint' => (string) (
                $row['vector_config_fingerprint']
            ),
        ];

        foreach ($expected as $field => $value) {
            if (
                ! array_key_exists($field, $operationContext)
                || (string) $operationContext[$field] !== (string) $value
            ) {
                return null;
            }
        }

        if (
            strtolower((string) $row['expected_content_hash'])
                !== strtolower((string) $operationContext['expected_sha256'])
            || (int) $row['expected_byte_length']
                !== (int) $operationContext['expected_length']
            || (string) $row['embedding_config_fingerprint']
                !== (string) $row['index_config_fingerprint']
            || (string) $row['chunker_config_fingerprint']
                !== (string) $row['chunk_config_fingerprint']
            || (string) $row['vector_config_fingerprint']
                !== $expectedVectorFingerprint
        ) {
            return null;
        }

        $claimOwner = (string) ($row['lease_owner'] ?? '');
        $fencingToken = (int) ($row['fencing_token'] ?? 0);
        $claimAttempt = (int) ($row['attempt_count'] ?? 0);
        if (
            $claimOwner === ''
            || $fencingToken < 1
            || $claimAttempt < 1
        ) {
            return null;
        }

        return [
            'outbox_event_id' => (string) $row['event_id'],
            'claim_owner' => $claimOwner,
            'fencing_token' => $fencingToken,
            'claim_attempt' => $claimAttempt,
            'execution_attempt_uuid' => (string) (
                $row['execution_attempt_uuid']
            ),
        ];
    }

    public function reserveClaimCredentialIssuance(
        string $eventId,
        string $operationId,
        string $correlationId,
        array $claimContext
    ): bool {
        $identity = $this->db->query(
            'SELECT o.id AS outbox_id, o.job_id
             FROM knowledge_ingestion_outbox o
             INNER JOIN knowledge_ingestion_jobs j ON j.id = o.job_id
             WHERE o.event_id = ?
               AND j.operation_id = ?
               AND j.correlation_id = ?
             LIMIT 1',
            [$eventId, $operationId, $correlationId]
        )->getRowArray();
        if ($identity === null) {
            return false;
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin delegated credential reservation.'
            );
        }

        try {
            $job = $this->db->query(
                'SELECT * FROM knowledge_ingestion_jobs
                 WHERE id = ? AND operation_id = ? AND correlation_id = ?
                 LIMIT 1 FOR UPDATE',
                [
                    (int) $identity['job_id'],
                    $operationId,
                    $correlationId,
                ]
            )->getRowArray();
            if ($job === null) {
                $this->db->transRollback();
                return false;
            }

            if ((int) ($job['target_generation_id'] ?? 0) <= 0) {
                $this->db->transRollback();
                return false;
            }
            $generation = $this->db->query(
                'SELECT id FROM knowledge_index_generations
                 WHERE id = ? LIMIT 1 FOR UPDATE',
                [(int) $job['target_generation_id']]
            )->getRowArray();
            if ($generation === null) {
                $this->db->transRollback();
                return false;
            }

            $outbox = $this->db->query(
                'SELECT * FROM knowledge_ingestion_outbox
                 WHERE id = ? AND job_id = ? AND event_id = ?
                 LIMIT 1 FOR UPDATE',
                [
                    (int) $identity['outbox_id'],
                    (int) $job['id'],
                    $eventId,
                ]
            )->getRowArray();
            if ($outbox === null) {
                $this->db->transRollback();
                return false;
            }

            $now = $this->databaseNow();
            $attempt = $this->db->query(
                'SELECT * FROM knowledge_indexing_execution_attempts
                 WHERE outbox_id = ?
                   AND job_id = ?
                   AND correlation_id = ?
                   AND claim_owner = ?
                   AND fencing_token = ?
                   AND claim_attempt = ?
                   AND execution_state = ?
                   AND credentials_issued_at IS NULL
                   AND active_job_id = ?
                 LIMIT 1 FOR UPDATE',
                [
                    (int) $outbox['id'],
                    (int) $job['id'],
                    $correlationId,
                    (string) ($claimContext['claim_owner'] ?? ''),
                    (int) ($claimContext['fencing_token'] ?? 0),
                    (int) ($claimContext['claim_attempt'] ?? 0),
                    KnowledgeIndexingExecutionAttemptService::STATE_PREPARED,
                    (int) $job['id'],
                ]
            )->getRowArray();
            if (
                $attempt === null
                || (int) $outbox['legacy_execution_unresolved'] !== 0
                || (string) $outbox['delivery_status']
                    !== self::STATUS_DISPATCHING
                || (string) ($outbox['lease_owner'] ?? '')
                    !== (string) ($claimContext['claim_owner'] ?? '')
                || (int) $outbox['fencing_token']
                    !== (int) ($claimContext['fencing_token'] ?? 0)
                || (int) $outbox['attempt_count']
                    !== (int) ($claimContext['claim_attempt'] ?? 0)
                || (string) ($outbox['lease_expires_at'] ?? '') <= $now
                || $this->db->table('knowledge_ingestion_outbox')
                    ->where('job_id', (int) $job['id'])
                    ->where('legacy_execution_unresolved', 1)
                    ->countAllResults() > 0
            ) {
                $this->db->transRollback();
                return false;
            }

            $updated = $this->db->table(
                'knowledge_indexing_execution_attempts'
            )
                ->where('id', (int) $attempt['id'])
                ->where('credentials_issued_at', null)
                ->where('execution_state', KnowledgeIndexingExecutionAttemptService::STATE_PREPARED)
                ->update([
                    'credentials_issued_at' => $now,
                    'updated_at' => $now,
                ]);
            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to reserve delegated credential issuance.'
                );
            }

            $auditInserted = $this->db->table(
                'knowledge_audit_events'
            )->insert([
                'event_id' => $this->newUuid(),
                'event_type' => 'KNOWLEDGE_INDEXING_EXECUTION_CREDENTIALS_ISSUED',
                'actor_type' => 'SYSTEM',
                'actor_user_id' => null,
                'document_id' => (int) $job['document_id'],
                'document_version_id' => (int) $job['document_version_id'],
                'job_id' => (int) $job['id'],
                'generation_id' => (int) $job['target_generation_id'],
                'operation_id' => $operationId,
                'correlation_id' => $correlationId,
                'previous_state' => 'NOT_ISSUED',
                'new_state' => 'ISSUED',
                'sequence_number' => (int) $claimContext['claim_attempt'],
                'fencing_version' => (int) $claimContext['fencing_token'],
                'metadata' => json_encode([
                    'execution_attempt_uuid' => (
                        $attempt['execution_attempt_uuid']
                    ),
                    'outbox_event_id' => $eventId,
                ], JSON_UNESCAPED_SLASHES),
                'outcome' => 'SUCCESS',
                'failure_code' => null,
                'created_at' => $now,
            ]);
            if ($auditInserted === false) {
                throw new RuntimeException(
                    'Unable to append delegated credential issuance audit.'
                );
            }

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit delegated credential reservation.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return true;
    }

    public function claimEligible(
        int $limit,
        string $owner,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS
    ): array {
        if ($limit <= 0 || $owner === '' || $leaseSeconds <= 0) {
            throw new InvalidArgumentException(
                'Outbox claim parameters are invalid.'
            );
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin outbox claim.'
            );
        }

        $claimed = [];
        $now = $this->databaseNow();
        $leaseExpiresAt = date(
            'Y-m-d H:i:s',
            strtotime($now) + $leaseSeconds
        );

        try {
            $candidates = $this->db->query(
                "SELECT o.id, o.job_id
                 FROM knowledge_ingestion_outbox o
                 WHERE o.delivery_status IN (?, ?)
                   AND o.attempt_count < o.max_attempts
                   AND (
                     o.next_attempt_at IS NULL
                     OR o.next_attempt_at <= ?
                   )
                   AND o.legacy_execution_unresolved = 0
                   AND NOT EXISTS (
                     SELECT 1
                     FROM knowledge_ingestion_outbox legacy
                     WHERE legacy.job_id = o.job_id
                       AND legacy.legacy_execution_unresolved = 1
                   )
                   AND NOT EXISTS (
                     SELECT 1
                     FROM knowledge_indexing_execution_attempts a
                     WHERE a.job_id = o.job_id
                       AND a.execution_state IN (?, ?, ?, ?)
                   )
                 ORDER BY o.available_at ASC, o.id ASC
                 LIMIT ?",
                [
                    self::STATUS_PENDING,
                    self::STATUS_RETRY_PENDING,
                    $now,
                    KnowledgeIndexingExecutionAttemptService::STATE_PREPARED,
                    KnowledgeIndexingExecutionAttemptService::STATE_STARTED,
                    KnowledgeIndexingExecutionAttemptService::STATE_RUNNING,
                    KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_REPORTED,
                    KnowledgeIndexingExecutionAttemptService::STATE_OUTCOME_UNKNOWN,
                    $limit,
                ]
            )->getResultArray();

            foreach ($candidates as $candidate) {
                $job = $this->db->query(
                    'SELECT * FROM knowledge_ingestion_jobs
                     WHERE id = ? LIMIT 1 FOR UPDATE',
                    [(int) $candidate['job_id']]
                )->getRowArray();
                if ($job === null) {
                    throw new RuntimeException(
                        'Outbox claim job was not found.'
                    );
                }

                $row = $this->db->query(
                    'SELECT * FROM knowledge_ingestion_outbox
                     WHERE id = ? AND job_id = ? LIMIT 1 FOR UPDATE',
                    [(int) $candidate['id'], (int) $job['id']]
                )->getRowArray();
                if (
                    $row === null
                    || ! in_array(
                        (string) $row['delivery_status'],
                        [self::STATUS_PENDING, self::STATUS_RETRY_PENDING],
                        true
                    )
                    || (int) $row['attempt_count']
                        >= (int) $row['max_attempts']
                    || (
                        $row['next_attempt_at'] !== null
                        && (string) $row['next_attempt_at']
                            > $this->databaseNow()
                    )
                    || ! $this->canStartNewAttempt($row, (int) $job['id'])
                ) {
                    continue;
                }

                $id = (int) $row['id'];
                $attemptCount = (int) $row['attempt_count'];
                $fencingToken = (int) $row['fencing_token'];
                $updated = $this->db->table('knowledge_ingestion_outbox')
                    ->where('id', $id)
                    ->whereIn('delivery_status', [
                        self::STATUS_PENDING,
                        self::STATUS_RETRY_PENDING,
                    ])
                    ->where('attempt_count', $attemptCount)
                    ->where('fencing_token', $fencingToken)
                    ->where('legacy_execution_unresolved', 0)
                    ->update([
                        'delivery_status' => self::STATUS_DISPATCHING,
                        'lease_owner' => $owner,
                        'lease_expires_at' => $leaseExpiresAt,
                        'fencing_token' => $fencingToken + 1,
                        'attempt_count' => $attemptCount + 1,
                        'last_attempt_at' => $now,
                        'next_attempt_at' => null,
                        'last_error_code' => null,
                        'last_error_details' => null,
                        'last_error_class' => null,
                    ]);

                if ($updated === false) {
                    throw new RuntimeException(
                        'Unable to claim the indexing outbox event.'
                    );
                }
                if ($this->db->affectedRows() !== 1) {
                    continue;
                }

                $claimedRow = $this->findClaimed(
                    $id,
                    $owner,
                    $fencingToken + 1
                );
                if ($claimedRow === null) {
                    throw new RuntimeException(
                        'Claimed outbox event could not be reloaded.'
                    );
                }

                $attempt = (new KnowledgeIndexingExecutionAttemptService(
                    $this->db
                ))->createPreparedWithinTransaction(
                    $claimedRow,
                    $job,
                    $owner,
                    $fencingToken + 1,
                    $attemptCount + 1
                );
                $claimedRow['execution_attempt_uuid'] = (
                    $attempt['execution_attempt_uuid']
                );
                $this->appendDispatchAudit(
                    $claimedRow,
                    'KNOWLEDGE_OUTBOX_CLAIMED',
                    'DISPATCHING',
                    'SUCCESS',
                    null
                );

                $claimed[] = [
                    'id' => $id,
                    'lease_owner' => $owner,
                    'fencing_token' => $fencingToken + 1,
                    'lease_expires_at' => $leaseExpiresAt,
                    'claim_attempt' => $attemptCount + 1,
                    'execution_attempt_uuid' => (
                        $attempt['execution_attempt_uuid']
                    ),
                ];
            }

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit outbox claim.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return $claimed;
    }

    public function renewLease(
        int $id,
        string $owner,
        int $fencingToken,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS
    ): bool {
        $leaseExpiresAt = date(
            'Y-m-d H:i:s',
            strtotime($this->databaseNow()) + $leaseSeconds
        );
        $row = $this->findClaimed($id, $owner, $fencingToken);
        if ($row === null) {
            return false;
        }

        $updated = $this->db->table('knowledge_ingestion_outbox')
            ->where('id', $id)
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_owner', $owner)
            ->where('fencing_token', $fencingToken)
            ->where('lease_expires_at >', $this->databaseNow())
            ->update([
                'lease_expires_at' => $leaseExpiresAt,
            ]);

        if ($updated === false
            || $this->db->affectedRows() !== 1
        ) {
            return false;
        }

        $this->appendDispatchAudit(
            $row,
            'KNOWLEDGE_OUTBOX_LEASE_RENEWED',
            self::STATUS_DISPATCHING,
            'SUCCESS',
            null
        );

        return true;
    }

    private function appendDispatchAudit(
        array $row,
        string $eventType,
        string $newState,
        string $outcome,
        ?string $failureCode
    ): void {
        $eventId = bin2hex(random_bytes(16));
        $eventId = substr($eventId, 0, 8)
            . '-'
            . substr($eventId, 8, 4)
            . '-'
            . substr($eventId, 12, 4)
            . '-'
            . substr($eventId, 16, 4)
            . '-'
            . substr($eventId, 20, 12);

        $inserted = $this->db->table('knowledge_audit_events')->insert([
            'event_id' => $eventId,
            'event_type' => $eventType,
            'actor_type' => 'SYSTEM',
            'actor_user_id' => null,
            'document_id' => (int) $row['document_id'],
            'document_version_id' => (int) $row['document_version_id'],
            'job_id' => (int) $row['job_id'],
            'generation_id' => isset($row['target_generation_id'])
                ? (int) $row['target_generation_id']
                : null,
            'operation_id' => $row['operation_id'] ?? null,
            'correlation_id' => $row['correlation_id'] ?? null,
            'previous_state' => (string) $row['delivery_status'],
            'new_state' => $newState,
            'sequence_number' => (int) ($row['attempt_count'] ?? 0),
            'fencing_version' => (int) ($row['fencing_token'] ?? 0),
            'metadata' => json_encode([
                'lease_owner' => $row['lease_owner'] ?? null,
                'outbox_event_id' => (string) $row['event_id'],
                'execution_attempt_uuid' => (
                    $row['execution_attempt_uuid'] ?? null
                ),
                'claim_attempt' => (int) ($row['attempt_count'] ?? 0),
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => $outcome,
            'failure_code' => $failureCode,
            'created_at' => $this->databaseNow(),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append outbox lifecycle audit.'
            );
        }
    }

    public function releaseLease(
        int $id,
        string $owner,
        int $fencingToken
    ): bool {
        $row = $this->findClaimed($id, $owner, $fencingToken);
        if ($row === null || ! $this->hasSafeResolvedAttempt($row)) {
            return false;
        }

        $updated = $this->db->table('knowledge_ingestion_outbox')
            ->where('id', $id)
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_owner', $owner)
            ->where('fencing_token', $fencingToken)
            ->update([
                'delivery_status' => self::STATUS_PENDING,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => $this->databaseNow(),
            ]);

        if ($updated === false
            || $this->db->affectedRows() !== 1
        ) {
            return false;
        }

        $this->appendDispatchAudit(
            $row,
            'KNOWLEDGE_OUTBOX_LEASE_RELEASED',
            self::STATUS_PENDING,
            'SUCCESS',
            null
        );

        return true;
    }

    public function markPublished(
        int $id,
        string $owner,
        int $fencingToken
    ): bool {
        $now = $this->databaseNow();
        $row = $this->findClaimed($id, $owner, $fencingToken);
        if ($row === null) {
            return false;
        }

        $updated = $this->db->table('knowledge_ingestion_outbox')
            ->where('id', $id)
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_owner', $owner)
            ->where('fencing_token', $fencingToken)
            ->where('lease_expires_at >', $now)
            ->update([
                'delivery_status' => self::STATUS_PUBLISHED,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'published_at' => $now,
                'next_attempt_at' => null,
                'last_error_code' => null,
                'last_error_details' => null,
                'last_error_class' => null,
            ]);

        if ($updated === false
            || $this->db->affectedRows() !== 1
        ) {
            return false;
        }

        $this->appendDispatchAudit(
            $row,
            'KNOWLEDGE_OUTBOX_PUBLISHED',
            self::STATUS_PUBLISHED,
            'SUCCESS',
            null
        );

        return true;
    }

    public function markRetryableFailure(
        int $id,
        string $owner,
        int $fencingToken,
        string $errorCode,
        string $errorClass,
        ?string $errorDetails,
        int $backoffSeconds
    ): bool {
        $row = $this->findClaimed($id, $owner, $fencingToken);
        if ($row === null || ! $this->hasSafeResolvedAttempt($row)) {
            return false;
        }

        $attemptCount = (int) $row['attempt_count'];
        $maxAttempts = (int) $row['max_attempts'];
        $backoffSeconds = max(1, min($backoffSeconds, 3600));
        $nextAttemptAt = date(
            'Y-m-d H:i:s',
            strtotime($this->databaseNow()) + $backoffSeconds
        );

        $updated = $this->db->table('knowledge_ingestion_outbox')
            ->where('id', $id)
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_owner', $owner)
            ->where('fencing_token', $fencingToken)
            ->where('attempt_count', $attemptCount)
            ->update([
                'delivery_status' => $attemptCount >= $maxAttempts
                    ? self::STATUS_PERMANENT_FAILED
                    : self::STATUS_RETRY_PENDING,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => $attemptCount >= $maxAttempts
                    ? null
                    : $nextAttemptAt,
                'last_error_code' => substr($errorCode, 0, 100),
                'last_error_details' => $errorDetails === null
                    ? null
                    : substr($errorDetails, 0, 2000),
                'last_error_class' => substr($errorClass, 0, 32),
            ]);

        if ($updated === false
            || $this->db->affectedRows() !== 1
        ) {
            return false;
        }

        $this->appendDispatchAudit(
            $row,
            'KNOWLEDGE_OUTBOX_RETRY_SCHEDULED',
            $attemptCount >= $maxAttempts
                ? self::STATUS_PERMANENT_FAILED
                : self::STATUS_RETRY_PENDING,
            'FAILURE',
            $errorCode
        );

        return true;
    }

    public function markPermanentFailure(
        int $id,
        string $owner,
        int $fencingToken,
        string $errorCode,
        string $errorClass,
        ?string $errorDetails
    ): bool {
        $row = $this->findClaimed($id, $owner, $fencingToken);
        if ($row === null || ! $this->hasSafeResolvedAttempt($row)) {
            return false;
        }

        $updated = $this->db->table('knowledge_ingestion_outbox')
            ->where('id', $id)
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_owner', $owner)
            ->where('fencing_token', $fencingToken)
            ->update([
                'delivery_status' => self::STATUS_PERMANENT_FAILED,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => null,
                'last_error_code' => substr($errorCode, 0, 100),
                'last_error_details' => $errorDetails === null
                    ? null
                    : substr($errorDetails, 0, 2000),
                'last_error_class' => substr($errorClass, 0, 32),
            ]);

        if ($updated === false
            || $this->db->affectedRows() !== 1
        ) {
            return false;
        }

        $this->appendDispatchAudit(
            $row,
            'KNOWLEDGE_OUTBOX_PERMANENT_FAILURE',
            self::STATUS_PERMANENT_FAILED,
            'FAILURE',
            $errorCode
        );

        return true;
    }

    public function recoverExpiredClaims(int $limit): int
    {
        if ($limit <= 0) {
            throw new InvalidArgumentException(
                'Expired-claim recovery limit is invalid.'
            );
        }
        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin expired-claim recovery.'
            );
        }

        $recovered = 0;
        try {
            $candidates = $this->db->query(
                'SELECT id, job_id FROM knowledge_ingestion_outbox
                 WHERE delivery_status = ?
                   AND lease_expires_at <= ?
                 ORDER BY lease_expires_at ASC, id ASC
                 LIMIT ?',
                [self::STATUS_DISPATCHING, $this->databaseNow(), $limit]
            )->getResultArray();

            foreach ($candidates as $candidate) {
                $job = $this->db->query(
                    'SELECT * FROM knowledge_ingestion_jobs
                     WHERE id = ? LIMIT 1 FOR UPDATE',
                    [(int) $candidate['job_id']]
                )->getRowArray();
                if ($job === null) {
                    throw new RuntimeException(
                        'Expired outbox claim job was not found.'
                    );
                }

                $row = $this->db->query(
                    'SELECT * FROM knowledge_ingestion_outbox
                     WHERE id = ? AND job_id = ? LIMIT 1 FOR UPDATE',
                    [(int) $candidate['id'], (int) $job['id']]
                )->getRowArray();
                $databaseNow = $this->databaseNow();
                if (
                    $row === null
                    || (string) $row['delivery_status']
                        !== self::STATUS_DISPATCHING
                    || (string) ($row['lease_expires_at'] ?? '')
                        > $databaseNow
                    || ! $this->hasSafeResolvedAttempt($row)
                ) {
                    continue;
                }

                $updated = $this->db->table('knowledge_ingestion_outbox')
                    ->where('id', (int) $row['id'])
                    ->where('job_id', (int) $job['id'])
                    ->where('delivery_status', self::STATUS_DISPATCHING)
                    ->where('lease_owner', $row['lease_owner'])
                    ->where('fencing_token', (int) $row['fencing_token'])
                    ->where('attempt_count', (int) $row['attempt_count'])
                    ->where('lease_expires_at <=', $databaseNow)
                    ->update([
                        'delivery_status' => self::STATUS_RETRY_PENDING,
                        'lease_owner' => null,
                        'lease_expires_at' => null,
                        'next_attempt_at' => $databaseNow,
                        'last_error_code' => 'LEASE_EXPIRED',
                        'last_error_class' => 'TRANSIENT',
                    ]);
                if ($updated === false) {
                    throw new RuntimeException(
                        'Unable to recover the expired outbox claim.'
                    );
                }
                if ($this->db->affectedRows() !== 1) {
                    continue;
                }

                $row['operation_id'] = $job['operation_id'] ?? null;
                $row['correlation_id'] = $job['correlation_id'] ?? null;
                $this->appendDispatchAudit(
                    $row,
                    'KNOWLEDGE_OUTBOX_CLAIM_RECOVERED',
                    self::STATUS_RETRY_PENDING,
                    'SUCCESS',
                    'LEASE_EXPIRED'
                );
                $recovered++;
            }

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit expired-claim recovery.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return $recovered;
    }

    private function canStartNewAttempt(array $outbox, int $jobId): bool
    {
        if ((int) ($outbox['legacy_execution_unresolved'] ?? 1) !== 0) {
            return false;
        }

        $legacy = $this->db->table('knowledge_ingestion_outbox')
            ->where('job_id', $jobId)
            ->where('legacy_execution_unresolved', 1)
            ->countAllResults();
        if ($legacy > 0) {
            return false;
        }

        $unresolved = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )
            ->where('job_id', $jobId)
            ->whereIn('execution_state', [
                KnowledgeIndexingExecutionAttemptService::STATE_PREPARED,
                KnowledgeIndexingExecutionAttemptService::STATE_STARTED,
                KnowledgeIndexingExecutionAttemptService::STATE_RUNNING,
                KnowledgeIndexingExecutionAttemptService::STATE_OUTCOME_UNKNOWN,
            ])
            ->countAllResults();
        if ($unresolved > 0) {
            return false;
        }

        $latestAttempt = $this->db->query(
            'SELECT * FROM knowledge_indexing_execution_attempts
             WHERE job_id = ?
             ORDER BY id DESC
             LIMIT 1 FOR UPDATE',
            [$jobId]
        )->getRowArray();
        if ($latestAttempt === null) {
            return (int) $outbox['attempt_count'] === 0
                && (int) $outbox['fencing_token'] === 0;
        }

        return (int) $latestAttempt['outbox_id'] === (int) $outbox['id']
            && (int) $latestAttempt['claim_attempt']
                === (int) $outbox['attempt_count']
            && (int) $latestAttempt['fencing_token']
                === (int) $outbox['fencing_token']
            && (int) ($latestAttempt['active_job_id'] ?? 0) === 0
            && KnowledgeIndexingExecutionAttemptService::isRedispatchSafeState(
                (string) $latestAttempt['execution_state']
            );
    }

    private function hasSafeResolvedAttempt(array $outbox): bool
    {
        if ((int) ($outbox['legacy_execution_unresolved'] ?? 1) !== 0) {
            return false;
        }

        $legacy = $this->db->table('knowledge_ingestion_outbox')
            ->where('job_id', (int) $outbox['job_id'])
            ->where('legacy_execution_unresolved', 1)
            ->countAllResults();
        if ($legacy > 0) {
            return false;
        }

        $attempt = $this->db->query(
            'SELECT * FROM knowledge_indexing_execution_attempts
             WHERE outbox_id = ?
               AND job_id = ?
               AND claim_owner = ?
               AND fencing_token = ?
               AND claim_attempt = ?
             LIMIT 1',
            [
                (int) $outbox['id'],
                (int) $outbox['job_id'],
                (string) $outbox['lease_owner'],
                (int) $outbox['fencing_token'],
                (int) $outbox['attempt_count'],
            ]
        )->getRowArray();

        return $attempt !== null
            && (int) ($attempt['active_job_id'] ?? 0) === 0
            && KnowledgeIndexingExecutionAttemptService::isRedispatchSafeState(
                (string) $attempt['execution_state']
            );
    }

    private function databaseNow(): string
    {
        $row = $this->db->query(
            'SELECT CURRENT_TIMESTAMP AS now'
        )->getRowArray();

        return (string) ($row['now'] ?? date('Y-m-d H:i:s'));
    }

    private function newUuid(): string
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
