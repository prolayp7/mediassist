<?php

namespace App\Services;

use App\Exceptions\AuthorizationException;
use App\Models\{KnowledgeIndexGenerationModel,KnowledgeAuditEventModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;

class KnowledgeIndexGenerationValidationService
{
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

    public function beginValidation(
        int $actorUserId,
        int $generationId
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $generation = $this->findGeneration($generationId);

        if ((string) $generation['lifecycle_status']
            !== KnowledgeIndexGenerationLifecycleService::STATUS_CANDIDATE
        ) {
            throw new InvalidArgumentException(
                'Only a candidate generation can begin validation.'
            );
        }

        $updated = (new KnowledgeIndexGenerationModel())->update(
            $generationId,
            [
                'validation_status' => 'PENDING',
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to begin generation validation.'
            );
        }

        $this->appendAuditEvent(
            $generation,
            $actorUserId,
            'KNOWLEDGE_INDEX_GENERATION_VALIDATION_STARTED',
            'PENDING'
        );

        return $this->findGeneration($generationId);
    }

    public function validate(
        int $actorUserId,
        int $generationId,
        array $facts
    ): array {
        $this->assertManagementAuthorization($actorUserId);
        $generation = $this->findGeneration($generationId);
        $issues = [];

        if ((string) $generation['lifecycle_status']
            !== KnowledgeIndexGenerationLifecycleService::STATUS_CANDIDATE
        ) {
            $issues[] = 'generation_not_candidate';
        }

        $expectedVersions = $facts['expected_document_versions'] ?? null;
        $indexingResults = $facts['indexing_results'] ?? null;
        $collection = $facts['collection'] ?? null;

        if (! is_array($expectedVersions)
            || $expectedVersions === []
        ) {
            $issues[] = 'expected_document_versions_unavailable';
        }

        if (! is_array($indexingResults)
            || $indexingResults === []
        ) {
            $issues[] = 'indexing_results_unavailable';
        }

        if (! is_array($collection)) {
            $issues[] = 'collection_validation_unavailable';
        }

        if ($expectedVersions !== null
            && is_array($expectedVersions)
        ) {
            foreach ($expectedVersions as $expected) {
                if (! is_array($expected)
                    || ! isset(
                        $expected['document_id'],
                        $expected['document_version_id']
                    )
                ) {
                    $issues[] = 'invalid_expected_document_version';
                    continue;
                }

                $this->validateAssociatedVersion(
                    (int) $generationId,
                    (int) $expected['document_id'],
                    (int) $expected['document_version_id'],
                    $issues
                );
            }
        }

        if (is_array($indexingResults)) {
            foreach ($indexingResults as $result) {
                $this->validateIndexingResult(
                    $generation,
                    $result,
                    $issues
                );
            }
        }

        if (is_array($collection)) {
            $this->validateCollectionFacts(
                $generation,
                $collection,
                $issues
            );
        }

        $validationStatus = $issues === [] ? 'VALID' : 'INVALID';
        $lifecycleStatus = $issues === []
            ? KnowledgeIndexGenerationLifecycleService::STATUS_VALIDATED
            : KnowledgeIndexGenerationLifecycleService::STATUS_FAILED;

        $now = date('Y-m-d H:i:s');
        $updated = (new KnowledgeIndexGenerationModel())->update(
            $generationId,
            [
                'validation_status' => $validationStatus,
                'lifecycle_status' => $lifecycleStatus,
                'failure_code' => $issues === []
                    ? null
                    : 'GENERATION_VALIDATION_FAILED',
                'failure_details' => $issues === []
                    ? null
                    : json_encode(
                        $issues,
                        JSON_UNESCAPED_SLASHES
                    ),
                'completed_at' => $lifecycleStatus
                    === KnowledgeIndexGenerationLifecycleService::STATUS_VALIDATED
                    ? $now
                    : $now,
            ]
        );

        if ($updated === false) {
            throw new RuntimeException(
                'Unable to record generation validation.'
            );
        }

        $this->appendAuditEvent(
            $generation,
            $actorUserId,
            'KNOWLEDGE_INDEX_GENERATION_VALIDATED',
            $validationStatus,
            $issues
        );

        return [
            'generation_id' => $generationId,
            'validation_status' => $validationStatus,
            'lifecycle_status' => $lifecycleStatus,
            'issues' => $issues,
        ];
    }

    private function validateAssociatedVersion(
        int $generationId,
        int $documentId,
        int $documentVersionId,
        array &$issues
    ): void {
        $approval = $this->db->table('knowledge_approval_events')
            ->where('generation_id', $generationId)
            ->where('document_id', $documentId)
            ->where('document_version_id', $documentVersionId)
            ->where('decision', 'approved')
            ->get()
            ->getRowArray();

        if ($approval === null) {
            $issues[] = 'document_version_not_approved_for_generation';
            return;
        }

        $job = $this->db->table('knowledge_ingestion_jobs')
            ->where('target_generation_id', $generationId)
            ->where('document_id', $documentId)
            ->where('document_version_id', $documentVersionId)
            ->where('status', 'INDEXED')
            ->get()
            ->getRowArray();

        if ($job === null) {
            $issues[] = 'document_version_indexing_incomplete';
        }
    }

    private function validateIndexingResult(
        array $generation,
        mixed $result,
        array &$issues
    ): void {
        if (! is_array($result)) {
            $issues[] = 'invalid_indexing_result';
            return;
        }

        $required = [
            'generation_id',
            'collection_name',
            'document_id',
            'document_version_id',
            'overall_status',
            'total_chunks_received',
            'total_vectors_written',
            'failed_chunk_count',
            'embedding_configuration_fingerprint',
        ];

        foreach ($required as $field) {
            if (! array_key_exists($field, $result)) {
                $issues[] = 'indexing_result_missing_' . $field;
                return;
            }
        }

        if ((string) $result['generation_id']
            !== (string) $generation['stable_id']
            || (string) $result['collection_name']
            !== (string) $generation['collection_id']
        ) {
            $issues[] = 'indexing_result_generation_or_collection_mismatch';
        }

        if ((string) $result['embedding_configuration_fingerprint']
            !== (string) $generation['index_config_fingerprint']
        ) {
            $issues[] = 'indexing_embedding_configuration_mismatch';
        }

        if ((string) $result['overall_status'] !== 'completed'
            || (int) $result['failed_chunk_count'] !== 0
            || (int) $result['total_vectors_written']
            !== (int) $result['total_chunks_received']
        ) {
            $issues[] = 'indexing_result_incomplete';
        }
    }

    private function validateCollectionFacts(
        array $generation,
        array $collection,
        array &$issues
    ): void {
        $required = [
            'collection_name',
            'embedding_model',
            'embedding_dimension',
            'distance_metric',
            'embedding_configuration_fingerprint',
            'collection_verified',
            'point_verification_succeeded',
        ];

        foreach ($required as $field) {
            if (! array_key_exists($field, $collection)) {
                $issues[] = 'collection_fact_missing_' . $field;
                return;
            }
        }

        if ((string) $collection['collection_name']
            !== (string) $generation['collection_id']
            || (string) $collection['embedding_model']
            !== (string) $generation['embedding_model']
            || (int) $collection['embedding_dimension']
            !== (int) $generation['embedding_dimension']
            || strtoupper((string) $collection['distance_metric'])
            !== 'COSINE'
            || (string) $collection['embedding_configuration_fingerprint']
            !== (string) $generation['index_config_fingerprint']
            || ($collection['collection_verified'] !== true)
            || ($collection['point_verification_succeeded'] !== true)
        ) {
            $issues[] = 'collection_configuration_or_verification_mismatch';
        }
    }

    private function findGeneration(int $generationId): array
    {
        $generation = (new KnowledgeIndexGenerationModel())
            ->find($generationId);

        if ($generation === null) {
            throw new InvalidArgumentException(
                'Index generation was not found.'
            );
        }

        return $generation;
    }

    private function appendAuditEvent(
        array $generation,
        int $actorUserId,
        string $eventType,
        string $validationStatus,
        array $issues = []
    ): void {
        $inserted = (new KnowledgeAuditEventModel())->insert([
            'event_id' => $this->uuid(),
            'event_type' => $eventType,
            'actor_type' => 'USER',
            'actor_user_id' => $actorUserId,
            'document_id' => null,
            'document_version_id' => null,
            'job_id' => null,
            'generation_id' => (int) $generation['id'],
            'operation_id' => (string) $generation['stable_id'],
            'correlation_id' => (string) $generation['stable_id'],
            'previous_state' => (string) $generation['lifecycle_status'],
            'new_state' => $validationStatus,
            'sequence_number' => null,
            'fencing_version' => null,
            'metadata' => json_encode([
                'validation_status' => $validationStatus,
                'issues' => $issues,
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => $issues === [] ? 'SUCCESS' : 'FAILURE',
            'failure_code' => $issues === []
                ? null
                : 'GENERATION_VALIDATION_FAILED',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append generation validation audit.'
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
