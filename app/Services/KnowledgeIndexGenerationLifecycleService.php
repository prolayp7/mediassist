<?php

namespace App\Services;

use App\Exceptions\AuthorizationException;
use App\Models\{KnowledgeActiveGenerationModel,KnowledgeAuditEventModel,KnowledgeIndexGenerationModel,KnowledgePromotionOperationModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KnowledgeIndexGenerationLifecycleService
{
    public const STATUS_CANDIDATE = 'CANDIDATE';
    public const STATUS_VALIDATED = 'VALIDATED';
    public const STATUS_PROMOTION_REQUESTED = 'PROMOTION_REQUESTED';
    public const STATUS_PROMOTION_COMMITTED = 'PROMOTION_COMMITTED';
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_SUPERSEDED = 'SUPERSEDED';
    public const STATUS_ROLLBACK_REQUESTED = 'ROLLBACK_REQUESTED';
    public const STATUS_ROLLED_BACK = 'ROLLED_BACK';
    public const STATUS_CLEANUP_ELIGIBLE = 'CLEANUP_ELIGIBLE';
    public const STATUS_CLEANUP_COMPLETED = 'CLEANUP_COMPLETED';
    public const STATUS_FAILED = 'FAILED';

    public const ALLOWED_TRANSITIONS = [
        self::STATUS_CANDIDATE => [
            self::STATUS_CANDIDATE,
            self::STATUS_VALIDATED,
            self::STATUS_FAILED,
        ],
        self::STATUS_VALIDATED => [
            self::STATUS_PROMOTION_REQUESTED,
            self::STATUS_FAILED,
        ],
        self::STATUS_PROMOTION_REQUESTED => [
            self::STATUS_PROMOTION_COMMITTED,
            self::STATUS_FAILED,
        ],
        self::STATUS_PROMOTION_COMMITTED => [
            self::STATUS_ACTIVE,
            self::STATUS_FAILED,
        ],
        self::STATUS_ACTIVE => [
            self::STATUS_SUPERSEDED,
            self::STATUS_ROLLBACK_REQUESTED,
        ],
        self::STATUS_SUPERSEDED => [
            self::STATUS_CLEANUP_ELIGIBLE,
            self::STATUS_ACTIVE,
        ],
        self::STATUS_ROLLBACK_REQUESTED => [
            self::STATUS_ROLLED_BACK,
            self::STATUS_FAILED,
        ],
        self::STATUS_ROLLED_BACK => [
            self::STATUS_CLEANUP_ELIGIBLE,
        ],
        self::STATUS_CLEANUP_ELIGIBLE => [
            self::STATUS_CLEANUP_COMPLETED,
        ],
        self::STATUS_CLEANUP_COMPLETED => [],
        self::STATUS_FAILED => [],
    ];

    private BaseConnection $db;
    private AuthorizationService $authorizationService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AuthorizationService $authorizationService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->authorizationService = $authorizationService
            ?? new AuthorizationService();
    }

    public function createGeneration(
        int $actorUserId,
        array $attributes
    ): array {
        $this->assertManagementAuthorization($actorUserId);

        $scopeKey = $this->validateScopeKey(
            (string) ($attributes['scope_key'] ?? '')
        );
        $collectionId = $this->validateCollectionId(
            (string) ($attributes['collection_id'] ?? '')
        );

        $required = [
            'embedding_provider',
            'embedding_model',
            'embedding_model_version',
            'embedding_dimension',
            'chunk_config_fingerprint',
            'index_config_fingerprint',
        ];
        foreach ($required as $field) {
            if (! is_string($attributes[$field] ?? null)
                && ! is_int($attributes[$field] ?? null)
            ) {
                throw new InvalidArgumentException(
                    'Generation configuration is incomplete.'
                );
            }
        }

        $stableId = $this->uuid();
        $now = date('Y-m-d H:i:s');

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin index-generation creation.'
            );
        }

        try {
            $sequenceNumber = $this->nextSequence($scopeKey);
            $model = new KnowledgeIndexGenerationModel();
            $inserted = $model->insert([
                'stable_id' => $stableId,
                'scope_key' => $scopeKey,
                'collection_id' => $collectionId,
                'sequence_number' => $sequenceNumber,
                'fencing_version' => 1,
                'embedding_provider' => trim(
                    (string) $attributes['embedding_provider']
                ),
                'embedding_model' => trim(
                    (string) $attributes['embedding_model']
                ),
                'embedding_model_version' => trim(
                    (string) $attributes['embedding_model_version']
                ),
                'embedding_dimension' => (int) $attributes['embedding_dimension'],
                'chunk_config_fingerprint' => $this->sha256Fingerprint(
                    (string) $attributes['chunk_config_fingerprint']
                ),
                'index_config_fingerprint' => $this->sha256Fingerprint(
                    (string) $attributes['index_config_fingerprint']
                ),
                'lifecycle_status' => self::STATUS_CANDIDATE,
                'validation_status' => 'PENDING',
                'previous_generation_id' => $attributes['previous_generation_id'] ?? null,
                'created_by' => $actorUserId,
                'created_at' => $now,
            ]);

            if ($inserted === false) {
                throw new RuntimeException(
                    'Unable to create index generation.'
                );
            }

            $generationId = (int) $model->getInsertID();
            $this->appendAuditEvent([
                'event_type' => 'KNOWLEDGE_INDEX_GENERATION_CREATED',
                'actor_user_id' => $actorUserId,
                'generation_id' => $generationId,
                'operation_id' => $stableId,
                'correlation_id' => $stableId,
                'new_state' => self::STATUS_CANDIDATE,
                'metadata' => [
                    'scope_key' => $scopeKey,
                    'collection_id' => $collectionId,
                    'sequence_number' => $sequenceNumber,
                ],
                'created_at' => $now,
            ]);

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit index-generation creation.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return [
            'generation_id' => $generationId,
            'stable_id' => $stableId,
            'scope_key' => $scopeKey,
            'collection_id' => $collectionId,
            'sequence_number' => $sequenceNumber,
            'lifecycle_status' => self::STATUS_CANDIDATE,
            'validation_status' => 'PENDING',
        ];
    }

    public function startBuild(int $actorUserId, int $generationId): array
    {
        return $this->transition(
            $actorUserId,
            $generationId,
            self::STATUS_CANDIDATE,
            'KNOWLEDGE_INDEX_GENERATION_BUILD_STARTED'
        );
    }

    public function beginValidation(int $actorUserId, int $generationId): array
    {
        return $this->transition(
            $actorUserId,
            $generationId,
            self::STATUS_CANDIDATE,
            'KNOWLEDGE_INDEX_GENERATION_VALIDATION_STARTED'
        );
    }

    public function markReady(int $actorUserId, int $generationId): array
    {
        $generation = $this->findGenerationForUpdate($generationId);

        if (($generation['validation_status'] ?? null) !== 'VALID') {
            throw new InvalidArgumentException(
                'Only a validated generation can become ready.'
            );
        }

        return $this->transition(
            $actorUserId,
            $generationId,
            self::STATUS_VALIDATED,
            'KNOWLEDGE_INDEX_GENERATION_READY'
        );
    }

    public function markFailed(
        int $actorUserId,
        int $generationId,
        string $failureCode,
        ?string $failureDetails = null
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $generation = $this->findGenerationForUpdate($generationId);
        $current = (string) $generation['lifecycle_status'];

        if (! in_array(
            self::STATUS_FAILED,
            self::ALLOWED_TRANSITIONS[$current] ?? [],
            true
        )) {
            throw new InvalidArgumentException(
                'The generation cannot fail from its current state.'
            );
        }

        $now = date('Y-m-d H:i:s');
        $updated = (new KnowledgeIndexGenerationModel())->update(
            $generationId,
            [
                'lifecycle_status' => self::STATUS_FAILED,
                'validation_status' => 'INVALID',
                'failure_code' => substr($failureCode, 0, 100),
                'failure_details' => $failureDetails,
                'completed_at' => $now,
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to fail index generation.'
            );
        }

        $this->appendAuditEvent([
            'event_type' => 'KNOWLEDGE_INDEX_GENERATION_FAILED',
            'actor_user_id' => $actorUserId,
            'generation_id' => $generationId,
            'operation_id' => (string) $generation['stable_id'],
            'correlation_id' => (string) $generation['stable_id'],
            'previous_state' => $current,
            'new_state' => self::STATUS_FAILED,
            'outcome' => 'FAILURE',
            'failure_code' => substr($failureCode, 0, 100),
            'metadata' => [],
            'created_at' => $now,
        ]);

        return $this->findGeneration($generationId);
    }

    public function promote(
        int $actorUserId,
        int $generationId,
        ?string $operationId = null
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $operationId = $operationId
            ?: $this->uuid();
        $this->validateUuid($operationId);

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin index promotion.'
            );
        }

        try {
            $target = $this->findGenerationForUpdate($generationId);
            $scopeKey = (string) $target['scope_key'];

            if (($target['lifecycle_status'] ?? null)
                !== self::STATUS_VALIDATED
                || ($target['validation_status'] ?? null) !== 'VALID'
            ) {
                throw new InvalidArgumentException(
                    'Only a fully validated generation may be promoted.'
                );
            }

            $existingOperation = (new KnowledgePromotionOperationModel())
                ->where('stable_id', $operationId)
                ->first();

            if ($existingOperation !== null) {
                if ((int) $existingOperation['target_generation_id']
                    !== $generationId
                    || (string) $existingOperation['scope_key'] !== $scopeKey
                ) {
                    throw new InvalidArgumentException(
                        'Promotion operation identifier conflicts.'
                    );
                }

                $this->db->transCommit();

                return $existingOperation;
            }

            $activeModel = new KnowledgeActiveGenerationModel();
            $activeRows = $this->db->query(
                'SELECT * FROM knowledge_active_generations
                 WHERE scope_key = ? FOR UPDATE',
                [$scopeKey]
            )->getResultArray();
            $active = $activeRows[0] ?? null;

            $sourceGenerationId = $active === null
                ? null
                : (int) $active['generation_id'];
            $expectedFencingVersion = $active === null
                ? 0
                : (int) $active['fencing_version'];
            $resultingFencingVersion = $expectedFencingVersion + 1;
            $promotionSequence = $this->nextPromotionSequence($scopeKey);
            $now = date('Y-m-d H:i:s');

            $operationModel = new KnowledgePromotionOperationModel();
            $inserted = $operationModel->insert([
                'stable_id' => $operationId,
                'scope_key' => $scopeKey,
                'source_generation_id' => $sourceGenerationId,
                'target_generation_id' => $generationId,
                'operation_type' => 'PROMOTE',
                'status' => 'REQUESTED',
                'expected_active_generation_id' => $sourceGenerationId,
                'resulting_active_generation_id' => null,
                'promotion_sequence' => $promotionSequence,
                'expected_fencing_version' => $expectedFencingVersion,
                'resulting_fencing_version' => null,
                'initiating_actor_id' => $actorUserId,
                'started_at' => $now,
            ]);

            if ($inserted === false) {
                throw new RuntimeException(
                    'Unable to create promotion operation.'
                );
            }

            $operationDbId = (int) $operationModel->getInsertID();

            $this->transitionWithoutAuthorization(
                $generationId,
                self::STATUS_VALIDATED,
                self::STATUS_PROMOTION_REQUESTED
            );

            $this->transitionWithoutAuthorization(
                $generationId,
                self::STATUS_PROMOTION_REQUESTED,
                self::STATUS_PROMOTION_COMMITTED
            );

            if ($active === null) {
                $activeModel->insert([
                    'scope_key' => $scopeKey,
                    'generation_id' => $generationId,
                    'collection_id' => (string) $target['collection_id'],
                    'fencing_version' => $resultingFencingVersion,
                    'promotion_operation_id' => $operationDbId,
                    'updated_by' => $actorUserId,
                    'updated_at' => $now,
                ]);
            } else {
                $updated = $this->db->table('knowledge_active_generations')
                    ->where('scope_key', $scopeKey)
                    ->where('generation_id', $sourceGenerationId)
                    ->where('fencing_version', $expectedFencingVersion)
                    ->update([
                        'generation_id' => $generationId,
                        'collection_id' => (string) $target['collection_id'],
                        'fencing_version' => $resultingFencingVersion,
                        'promotion_operation_id' => $operationDbId,
                        'updated_by' => $actorUserId,
                        'updated_at' => $now,
                    ]);

                if ($updated === false
                    || $this->db->affectedRows() !== 1
                ) {
                    throw new RuntimeException(
                        'Active-generation fencing conflict.'
                    );
                }
            }

            $this->transitionWithoutAuthorization(
                $generationId,
                self::STATUS_PROMOTION_COMMITTED,
                self::STATUS_ACTIVE
            );

            if ($sourceGenerationId !== null) {
                $this->transitionWithoutAuthorization(
                    $sourceGenerationId,
                    self::STATUS_ACTIVE,
                    self::STATUS_SUPERSEDED
                );
            }

            $operationModel->update($operationDbId, [
                'status' => 'COMMITTED',
                'resulting_active_generation_id' => $generationId,
                'resulting_fencing_version' => $resultingFencingVersion,
                'completed_at' => $now,
            ]);

            (new KnowledgeIndexGenerationModel())->update(
                $generationId,
                [
                    'promotion_operation_id' => $operationDbId,
                    'activated_at' => $now,
                    'completed_at' => $now,
                ]
            );

            $this->appendAuditEvent([
                'event_type' => 'KNOWLEDGE_INDEX_GENERATION_PROMOTED',
                'actor_user_id' => $actorUserId,
                'generation_id' => $generationId,
                'operation_id' => $operationId,
                'correlation_id' => $operationId,
                'previous_state' => $sourceGenerationId === null
                    ? null
                    : self::STATUS_ACTIVE,
                'new_state' => self::STATUS_ACTIVE,
                'sequence_number' => $promotionSequence,
                'fencing_version' => $resultingFencingVersion,
                'metadata' => [
                    'scope_key' => $scopeKey,
                    'source_generation_id' => $sourceGenerationId,
                    'target_generation_id' => $generationId,
                ],
                'created_at' => $now,
            ]);

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit index promotion.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return $this->findPromotionOperationByStableId($operationId);
    }

    public function rollback(
        int $actorUserId,
        int $activeGenerationId,
        ?string $operationId = null
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $operationId = $operationId
            ?: $this->uuid();
        $this->validateUuid($operationId);

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin index rollback.'
            );
        }

        try {
            $activeGeneration = $this->findGenerationForUpdate(
                $activeGenerationId
            );
            $scopeKey = (string) $activeGeneration['scope_key'];

            if ((string) $activeGeneration['lifecycle_status']
                !== self::STATUS_ACTIVE
            ) {
                throw new InvalidArgumentException(
                    'Only the active generation can be rolled back.'
                );
            }

            $existingOperation = (new KnowledgePromotionOperationModel())
                ->where('stable_id', $operationId)
                ->first();

            if ($existingOperation !== null) {
                if ((int) $existingOperation['source_generation_id']
                    !== $activeGenerationId
                    || (string) $existingOperation['operation_type']
                    !== 'ROLLBACK'
                ) {
                    throw new InvalidArgumentException(
                        'Rollback operation identifier conflicts.'
                    );
                }

                $this->db->transCommit();

                return $existingOperation;
            }

            $previousGenerationId = (int) (
                $activeGeneration['previous_generation_id'] ?? 0
            );
            if ($previousGenerationId <= 0) {
                throw new InvalidArgumentException(
                    'The active generation has no valid rollback target.'
                );
            }

            $previousGeneration = $this->findGenerationForUpdate(
                $previousGenerationId
            );
            if ((string) $previousGeneration['scope_key'] !== $scopeKey
                || (string) $previousGeneration['lifecycle_status']
                !== self::STATUS_SUPERSEDED
            ) {
                throw new InvalidArgumentException(
                    'The rollback target is not a valid superseded generation.'
                );
            }

            $activeRows = $this->db->query(
                'SELECT * FROM knowledge_active_generations
                 WHERE scope_key = ? FOR UPDATE',
                [$scopeKey]
            )->getResultArray();
            $activePointer = $activeRows[0] ?? null;

            if ($activePointer === null
                || (int) $activePointer['generation_id']
                !== $activeGenerationId
            ) {
                throw new RuntimeException(
                    'Active-generation pointer changed unexpectedly.'
                );
            }

            $expectedFencingVersion = (int) (
                $activePointer['fencing_version'] ?? 0
            );
            $resultingFencingVersion = $expectedFencingVersion + 1;
            $promotionSequence = $this->nextPromotionSequence($scopeKey);
            $now = date('Y-m-d H:i:s');

            $operationModel = new KnowledgePromotionOperationModel();
            $inserted = $operationModel->insert([
                'stable_id' => $operationId,
                'scope_key' => $scopeKey,
                'source_generation_id' => $activeGenerationId,
                'target_generation_id' => $previousGenerationId,
                'operation_type' => 'ROLLBACK',
                'status' => 'REQUESTED',
                'expected_active_generation_id' => $activeGenerationId,
                'promotion_sequence' => $promotionSequence,
                'expected_fencing_version' => $expectedFencingVersion,
                'initiating_actor_id' => $actorUserId,
                'started_at' => $now,
            ]);

            if ($inserted === false) {
                throw new RuntimeException(
                    'Unable to create rollback operation.'
                );
            }

            $operationDbId = (int) $operationModel->getInsertID();

            $this->transitionWithoutAuthorization(
                $activeGenerationId,
                self::STATUS_ACTIVE,
                self::STATUS_ROLLBACK_REQUESTED
            );
            $this->transitionWithoutAuthorization(
                $activeGenerationId,
                self::STATUS_ROLLBACK_REQUESTED,
                self::STATUS_ROLLED_BACK
            );
            $this->transitionWithoutAuthorization(
                $previousGenerationId,
                self::STATUS_SUPERSEDED,
                self::STATUS_ACTIVE
            );

            $updated = $this->db->table('knowledge_active_generations')
                ->where('scope_key', $scopeKey)
                ->where('generation_id', $activeGenerationId)
                ->where('fencing_version', $expectedFencingVersion)
                ->update([
                    'generation_id' => $previousGenerationId,
                    'collection_id' => (string) $previousGeneration['collection_id'],
                    'fencing_version' => $resultingFencingVersion,
                    'promotion_operation_id' => $operationDbId,
                    'updated_by' => $actorUserId,
                    'updated_at' => $now,
                ]);

            if ($updated === false
                || $this->db->affectedRows() !== 1
            ) {
                throw new RuntimeException(
                    'Active-generation rollback fencing conflict.'
                );
            }

            $operationModel->update($operationDbId, [
                'status' => 'COMMITTED',
                'resulting_active_generation_id' => $previousGenerationId,
                'resulting_fencing_version' => $resultingFencingVersion,
                'completed_at' => $now,
            ]);

            (new KnowledgeIndexGenerationModel())->update(
                $activeGenerationId,
                [
                    'promotion_operation_id' => $operationDbId,
                    'deactivated_at' => $now,
                ]
            );
            (new KnowledgeIndexGenerationModel())->update(
                $previousGenerationId,
                [
                    'promotion_operation_id' => $operationDbId,
                    'activated_at' => $now,
                    'deactivated_at' => null,
                ]
            );

            $this->appendAuditEvent([
                'event_type' => 'KNOWLEDGE_INDEX_GENERATION_ROLLBACK_COMMITTED',
                'actor_user_id' => $actorUserId,
                'generation_id' => $previousGenerationId,
                'operation_id' => $operationId,
                'correlation_id' => $operationId,
                'previous_state' => self::STATUS_ACTIVE,
                'new_state' => self::STATUS_ACTIVE,
                'sequence_number' => $promotionSequence,
                'fencing_version' => $resultingFencingVersion,
                'metadata' => [
                    'scope_key' => $scopeKey,
                    'source_generation_id' => $activeGenerationId,
                    'target_generation_id' => $previousGenerationId,
                ],
                'created_at' => $now,
            ]);

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit index rollback.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return $this->findPromotionOperationByStableId($operationId);
    }

    public function retire(
        int $actorUserId,
        int $generationId
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $generation = $this->findGenerationForUpdate($generationId);
        $current = (string) $generation['lifecycle_status'];

        if ($current === self::STATUS_ACTIVE) {
            throw new InvalidArgumentException(
                'The active generation cannot be retired.'
            );
        }

        $pendingOperations = $this->db->table(
            'knowledge_promotion_operations'
        )
            ->where('target_generation_id', $generationId)
            ->whereIn('status', ['REQUESTED', 'COMMITTED'])
            ->countAllResults();

        if ($pendingOperations > 0) {
            throw new InvalidArgumentException(
                'The generation has unresolved promotion operations.'
            );
        }

        if ($current === self::STATUS_SUPERSEDED) {
            return $this->findGeneration($generationId);
        }

        $now = date('Y-m-d H:i:s');
        $updated = (new KnowledgeIndexGenerationModel())->update(
            $generationId,
            [
                'lifecycle_status' => self::STATUS_SUPERSEDED,
                'deactivated_at' => $now,
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to retire index generation.'
            );
        }

        $this->appendAuditEvent([
            'event_type' => 'KNOWLEDGE_INDEX_GENERATION_RETIRED',
            'actor_user_id' => $actorUserId,
            'generation_id' => $generationId,
            'operation_id' => (string) $generation['stable_id'],
            'correlation_id' => (string) $generation['stable_id'],
            'previous_state' => $current,
            'new_state' => self::STATUS_SUPERSEDED,
            'metadata' => [],
            'created_at' => $now,
        ]);

        return $this->findGeneration($generationId);
    }

    private function transition(
        int $actorUserId,
        int $generationId,
        string $toStatus,
        string $eventType
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $generation = $this->findGenerationForUpdate($generationId);
        $fromStatus = (string) $generation['lifecycle_status'];

        if (! $this->canTransition($fromStatus, $toStatus)) {
            throw new InvalidArgumentException(
                'Invalid index-generation state transition.'
            );
        }

        $model = new KnowledgeIndexGenerationModel();
        $updated = $model->update(
            $generationId,
            [
                'lifecycle_status' => $toStatus,
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to update index-generation lifecycle.'
            );
        }

        $this->appendAuditEvent([
            'event_type' => $eventType,
            'actor_user_id' => $actorUserId,
            'generation_id' => $generationId,
            'operation_id' => (string) $generation['stable_id'],
            'correlation_id' => (string) $generation['stable_id'],
            'previous_state' => $fromStatus,
            'new_state' => $toStatus,
            'metadata' => [],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->findGeneration($generationId);
    }

    private function transitionWithoutAuthorization(
        int $generationId,
        string $fromStatus,
        string $toStatus
    ): void {
        $generation = $this->findGenerationForUpdate($generationId);
        if ((string) $generation['lifecycle_status'] !== $fromStatus) {
            throw new RuntimeException(
                'Index-generation lifecycle changed unexpectedly.'
            );
        }

        if (! $this->canTransition($fromStatus, $toStatus)) {
            throw new RuntimeException(
                'Invalid internal index-generation transition.'
            );
        }

        $updated = (new KnowledgeIndexGenerationModel())->update(
            $generationId,
            [
                'lifecycle_status' => $toStatus,
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to update index-generation lifecycle.'
            );
        }
    }

    private function findGenerationForUpdate(int $generationId): array
    {
        $generation = $this->db->table('knowledge_index_generations')
            ->where('id', $generationId)
            ->get()
            ->getRowArray();

        if ($generation === null) {
            throw new InvalidArgumentException(
                'Index generation was not found.'
            );
        }

        $this->db->query(
            'SELECT id FROM knowledge_index_generations WHERE id = ? FOR UPDATE',
            [$generationId]
        );

        return $generation;
    }

    private function findGeneration(int $generationId): array
    {
        $generation = (new KnowledgeIndexGenerationModel())
            ->find($generationId);

        if ($generation === null) {
            throw new RuntimeException(
                'Index generation was not found.'
            );
        }

        return $generation;
    }

    private function findPromotionOperationByStableId(string $operationId): array
    {
        $operation = (new KnowledgePromotionOperationModel())
            ->where('stable_id', $operationId)
            ->first();

        if ($operation === null) {
            throw new RuntimeException(
                'Promotion operation was not found.'
            );
        }

        return $operation;
    }

    private function nextSequence(string $scopeKey): int
    {
        $row = $this->db->table('knowledge_index_generations')
            ->selectMax('sequence_number', 'sequence_number')
            ->where('scope_key', $scopeKey)
            ->get()
            ->getRowArray();

        return ((int) ($row['sequence_number'] ?? 0)) + 1;
    }

    private function nextPromotionSequence(string $scopeKey): int
    {
        $row = $this->db->table('knowledge_promotion_operations')
            ->selectMax('promotion_sequence', 'promotion_sequence')
            ->where('scope_key', $scopeKey)
            ->get()
            ->getRowArray();

        return ((int) ($row['promotion_sequence'] ?? 0)) + 1;
    }

    private function appendAuditEvent(array $event): void
    {
        $inserted = (new KnowledgeAuditEventModel())->insert([
            'event_id' => $this->uuid(),
            'event_type' => $event['event_type'],
            'actor_type' => 'USER',
            'actor_user_id' => $event['actor_user_id'] ?? null,
            'document_id' => null,
            'document_version_id' => null,
            'job_id' => null,
            'generation_id' => $event['generation_id'] ?? null,
            'operation_id' => $event['operation_id'] ?? null,
            'correlation_id' => $event['correlation_id'] ?? null,
            'previous_state' => $event['previous_state'] ?? null,
            'new_state' => $event['new_state'] ?? null,
            'sequence_number' => $event['sequence_number'] ?? null,
            'fencing_version' => $event['fencing_version'] ?? null,
            'metadata' => json_encode(
                $event['metadata'] ?? [],
                JSON_UNESCAPED_SLASHES
            ),
            'outcome' => $event['outcome'] ?? 'SUCCESS',
            'failure_code' => $event['failure_code'] ?? null,
            'created_at' => $event['created_at'] ?? date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append knowledge audit event.'
            );
        }
    }

    private function assertManagementAuthorization(int $actorUserId): void
    {
        $this->authorizationService->requireSuperAdmin($actorUserId);

        if (! $this->authorizationService->hasPermission(
            $actorUserId,
            'knowledge.manage'
        )) {
            throw new AuthorizationException(
                'Knowledge management authorization is required.'
            );
        }
    }

    private function canTransition(
        string $fromStatus,
        string $toStatus
    ): bool {
        return in_array(
            $toStatus,
            self::ALLOWED_TRANSITIONS[$fromStatus] ?? [],
            true
        );
    }

    private function validateScopeKey(string $scopeKey): string
    {
        $scopeKey = trim($scopeKey);

        if (! preg_match(
            '/\A(?:kb:[a-z0-9_-]+:(?:general|staff)|tenant:[a-z0-9_-]+:kb:[a-z0-9_-]+:(?:general|staff))\z/',
            $scopeKey
        )) {
            throw new InvalidArgumentException(
                'Invalid knowledge scope key.'
            );
        }

        return $scopeKey;
    }

    private function validateCollectionId(string $collectionId): string
    {
        $collectionId = trim($collectionId);
        if (! preg_match(
            '/\A[a-zA-Z0-9_-]{1,255}\z/',
            $collectionId
        ) || ! str_starts_with(
            $collectionId,
            'mediassist_knowledge_'
        )) {
            throw new InvalidArgumentException(
                'Invalid Qdrant collection identifier.'
            );
        }

        return $collectionId;
    }

    private function sha256Fingerprint(string $value): string
    {
        $value = trim($value);
        if (preg_match('/\A[a-f0-9]{64}\z/i', $value) !== 1) {
            throw new InvalidArgumentException(
                'Invalid configuration fingerprint.'
            );
        }

        return strtolower($value);
    }

    private function validateUuid(string $uuid): void
    {
        if (preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
            $uuid
        ) !== 1) {
            throw new InvalidArgumentException(
                'Invalid operation identifier.'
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
}
