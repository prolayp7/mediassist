<?php

namespace App\Models;

use CodeIgniter\Model;

class KnowledgeStorageOperationModel extends Model
{
    public const OPERATION_PROMOTE_ORIGINAL = 'PROMOTE_ORIGINAL';

    public const STATUS_PENDING_PROMOTION = 'pending_promotion';
    public const STATUS_PROMOTING = 'promoting';
    public const STATUS_PROMOTED = 'promoted';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CLEANUP_PENDING = 'cleanup_pending';

    /**
     * Allowed transitions:
     * pending_promotion -> promoting|failed|cleanup_pending
     * promoting -> promoted|failed|cleanup_pending
     * failed -> pending_promotion|promoting|cleanup_pending
     * promoted -> cleanup_pending
     * cleanup_pending -> promoted|failed
     */
    public const ALLOWED_TRANSITIONS = [
        self::STATUS_PENDING_PROMOTION => [
            self::STATUS_PROMOTING,
            self::STATUS_FAILED,
            self::STATUS_CLEANUP_PENDING,
        ],
        self::STATUS_PROMOTING => [
            self::STATUS_PROMOTED,
            self::STATUS_FAILED,
            self::STATUS_CLEANUP_PENDING,
        ],
        self::STATUS_PROMOTED => [
            self::STATUS_CLEANUP_PENDING,
        ],
        self::STATUS_FAILED => [
            self::STATUS_PENDING_PROMOTION,
            self::STATUS_PROMOTING,
            self::STATUS_CLEANUP_PENDING,
        ],
        self::STATUS_CLEANUP_PENDING => [
            self::STATUS_PROMOTED,
            self::STATUS_FAILED,
        ],
    ];

    protected $table = 'knowledge_storage_operations';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $protectFields = true;
    protected $allowedFields = [
        'operation_id',
        'document_id',
        'document_version_id',
        'operation_type',
        'quarantine_storage_key',
        'final_storage_key',
        'expected_sha256',
        'status',
        'attempt_count',
        'max_attempts',
        'fencing_version',
        'last_error_code',
        'completed_at',
    ];
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    public function canTransition(
        string $fromStatus,
        string $toStatus
    ): bool {
        return in_array(
            $toStatus,
            self::ALLOWED_TRANSITIONS[$fromStatus] ?? [],
            true
        );
    }

    public function assertTransition(
        string $fromStatus,
        string $toStatus
    ): void {
        if (! $this->canTransition($fromStatus, $toStatus)) {
            throw new \InvalidArgumentException(
                'Invalid knowledge storage operation transition.'
            );
        }
    }
}
