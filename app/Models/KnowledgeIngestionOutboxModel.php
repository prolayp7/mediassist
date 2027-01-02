<?php

namespace App\Models;

use App\Models\KnowledgeAuditEventModel;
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
        $row = $this->db->table('knowledge_ingestion_outbox')
            ->where('id', $id)
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_owner', $owner)
            ->where('fencing_token', $fencingToken)
            ->get()
            ->getRowArray();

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
                g.embedding_dimension
             FROM knowledge_ingestion_outbox o
             INNER JOIN knowledge_ingestion_jobs j ON j.id = o.job_id
             INNER JOIN knowledge_index_generations g
                ON g.id = j.target_generation_id
             WHERE o.event_id = ?
               AND j.operation_id = ?
               AND j.correlation_id = ?
               AND o.document_id = j.document_id
               AND o.document_version_id = j.document_version_id
               AND j.status NOT IN ('INDEXED', 'FAILED')
               AND o.delivery_status = ?
               AND o.lease_owner IS NOT NULL
               AND o.lease_expires_at > CURRENT_TIMESTAMP
             LIMIT 1",
            [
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
        ];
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
            $rows = $this->db->query(
                "SELECT id, attempt_count, fencing_token
                 FROM knowledge_ingestion_outbox
                 WHERE (
                     delivery_status = ?
                     OR delivery_status = ?
                 )
                   AND attempt_count < max_attempts
                   AND (
                     next_attempt_at IS NULL
                     OR next_attempt_at <= ?
                   )
                 ORDER BY available_at ASC, id ASC
                 LIMIT ? FOR UPDATE",
                [
                    self::STATUS_PENDING,
                    self::STATUS_RETRY_PENDING,
                    $now,
                    $limit,
                ]
            )->getResultArray();

            foreach ($rows as $row) {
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

                if ($updated !== false
                    && $this->db->affectedRows() === 1
                ) {
                    $claimedRow = $this->findClaimed(
                        $id,
                        $owner,
                        $fencingToken + 1
                    );
                    if ($claimedRow !== null) {
                        $this->appendDispatchAudit(
                            $claimedRow,
                            'KNOWLEDGE_OUTBOX_CLAIMED',
                            'DISPATCHING',
                            'SUCCESS',
                            null
                        );
                    }

                    $claimed[] = [
                        'id' => $id,
                        'lease_owner' => $owner,
                        'fencing_token' => $fencingToken + 1,
                        'lease_expires_at' => $leaseExpiresAt,
                    ];
                }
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

        $inserted = (new KnowledgeAuditEventModel())->insert([
            'event_id' => $eventId,
            'event_type' => $eventType,
            'actor_type' => 'SYSTEM',
            'actor_user_id' => null,
            'document_id' => (int) $row['document_id'],
            'document_version_id' => (int) $row['document_version_id'],
            'job_id' => (int) $row['job_id'],
            'generation_id' => null,
            'operation_id' => (string) $row['event_id'],
            'correlation_id' => (string) $row['event_id'],
            'previous_state' => (string) $row['delivery_status'],
            'new_state' => $newState,
            'sequence_number' => null,
            'fencing_version' => (int) ($row['fencing_token'] ?? 0),
            'metadata' => json_encode([
                'lease_owner' => $row['lease_owner'] ?? null,
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => $outcome,
            'failure_code' => $failureCode,
            'created_at' => date('Y-m-d H:i:s'),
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
        if ($row === null) {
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
        if ($row === null) {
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
        if ($row === null) {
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
        $now = $this->databaseNow();
        $updated = $this->db->table('knowledge_ingestion_outbox')
            ->where('delivery_status', self::STATUS_DISPATCHING)
            ->where('lease_expires_at <=', $now)
            ->limit($limit)
            ->update([
                'delivery_status' => self::STATUS_RETRY_PENDING,
                'lease_owner' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => $now,
                'last_error_code' => 'LEASE_EXPIRED',
                'last_error_class' => 'TRANSIENT',
            ]);

        return $updated === false
            ? 0
            : $this->db->affectedRows();
    }

    private function databaseNow(): string
    {
        $row = $this->db->query(
            'SELECT CURRENT_TIMESTAMP AS now'
        )->getRowArray();

        return (string) ($row['now'] ?? date('Y-m-d H:i:s'));
    }
}
