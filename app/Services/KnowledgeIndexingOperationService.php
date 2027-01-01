<?php

namespace App\Services;

use App\Models\KnowledgeAuditEventModel;
use App\Models\KnowledgeIndexGenerationModel;
use App\Models\KnowledgeIngestionJobModel;
use App\Models\KnowledgeIngestionOutboxModel;
use App\Models\KnowledgeJobReplayOperationModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KnowledgeIndexingOperationService
{
    private const CONTRACT_VERSION = '5f-p6a-v1';

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function createOrReuse(array $request): array
    {
        $this->validateRequest($request);

        $operationId = (string) $request['operation_id'];
        $correlationId = (string) $request['correlation_id'];
        $organizationId = (string) $request['organization_id'];
        $generationStableId = (string) $request['generation_id'];
        $documentId = (int) $request['document_id'];
        $documentVersionId = (int) $request['document_version_id'];

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin indexing operation creation.'
            );
        }

        try {
            $existing = (new KnowledgeIngestionJobModel())
                ->where('operation_id', $operationId)
                ->first();

            if ($existing !== null) {
                $this->validateExistingIdentity(
                    $existing,
                    $request
                );
                $this->db->transCommit();

                $outbox = (new KnowledgeIngestionOutboxModel())
                    ->where('job_id', (int) $existing['id'])
                    ->first();

                return [
                    'status' => 'reused',
                    'operation_id' => $operationId,
                    'correlation_id' => $correlationId,
                    'job_id' => (int) $existing['id'],
                    'outbox_event_id' => $outbox === null
                        ? null
                        : (string) $outbox['event_id'],
                ];
            }

            $generation = (new KnowledgeIndexGenerationModel())
                ->where('stable_id', $generationStableId)
                ->first();

            if ($generation === null) {
                throw new InvalidArgumentException(
                    'Index generation was not found.'
                );
            }

            $allowedStates = [
                KnowledgeIndexGenerationLifecycleService::STATUS_CANDIDATE,
                KnowledgeIndexGenerationLifecycleService::STATUS_VALIDATED,
            ];
            if (! in_array(
                (string) $generation['lifecycle_status'],
                $allowedStates,
                true
            )) {
                throw new InvalidArgumentException(
                    'Generation state does not permit indexing.'
                );
            }

            $document = $this->db->table('knowledge_documents')
                ->where('id', $documentId)
                ->where('deleted_at', null)
                ->get()
                ->getRowArray();
            $version = $this->db->table('knowledge_document_versions')
                ->where('id', $documentVersionId)
                ->where('document_id', $documentId)
                ->get()
                ->getRowArray();

            if ($document === null
                || $version === null
                || (int) ($document['current_version_id'] ?? 0)
                !== $documentVersionId
            ) {
                throw new InvalidArgumentException(
                    'Document/version identity is invalid.'
                );
            }

            $contentHash = strtolower(
                (string) $request['expected_content_hash']
            );
            if (! hash_equals(
                $contentHash,
                strtolower((string) $version['sha256'])
            )) {
                throw new InvalidArgumentException(
                    'Document content hash mismatch.'
                );
            }

            $byteLength = (int) $request['expected_byte_length'];
            if ($byteLength !== (int) $version['file_size']) {
                throw new InvalidArgumentException(
                    'Document byte length mismatch.'
                );
            }

            $configuredOrganization = (string) env(
                'RAG_INTERNAL_ORGANIZATION_ID',
                'mediassist'
            );
            if ($organizationId !== $configuredOrganization) {
                throw new InvalidArgumentException(
                    'Organization authorization failed.'
                );
            }

            $this->validateGenerationConfiguration(
                $generation,
                $request
            );

            $now = date('Y-m-d H:i:s');
            $jobModel = new KnowledgeIngestionJobModel();
            $jobInserted = $jobModel->insert([
                'stable_id' => $this->uuid(),
                'document_id' => $documentId,
                'document_version_id' => $documentVersionId,
                'target_generation_id' => (int) $generation['id'],
                'operation_id' => $operationId,
                'correlation_id' => $correlationId,
                'organization_id' => $organizationId,
                'contract_version' => self::CONTRACT_VERSION,
                'expected_content_hash' => $contentHash,
                'expected_byte_length' => $byteLength,
                'expected_chunk_count' => $request['expected_chunk_count'] ?? null,
                'embedding_model' => (string) $request['embedding_model'],
                'embedding_config_fingerprint' => (string) $request['embedding_config_fingerprint'],
                'chunker_config_fingerprint' => (string) $request['chunker_config_fingerprint'],
                'vector_config_fingerprint' => (string) $request['vector_config_fingerprint'],
                'job_type' => 'INDEX_DOCUMENT',
                'status' => 'QUEUED',
                'attempt_count' => 0,
                'max_attempts' => 5,
                'available_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($jobInserted === false) {
                throw new RuntimeException(
                    'Unable to create indexing ingestion job.'
                );
            }

            $jobId = (int) $jobModel->getInsertID();
            $payload = json_encode(
                $this->operationPayload(
                    $request,
                    $jobId,
                    (string) $generation['id']
                ),
                JSON_UNESCAPED_SLASHES
            );

            if (! is_string($payload)) {
                throw new RuntimeException(
                    'Unable to serialize indexing operation.'
                );
            }

            $eventId = $this->uuid();
            $outboxModel = new KnowledgeIngestionOutboxModel();
            $outboxInserted = $outboxModel->insert([
                'event_id' => $eventId,
                'event_type' => 'INDEXING_REQUESTED',
                'document_id' => $documentId,
                'document_version_id' => $documentVersionId,
                'job_id' => $jobId,
                'payload_hash' => hash('sha256', $payload),
                'payload' => $payload,
                'delivery_status' => 'PENDING',
                'attempt_count' => 0,
                'available_at' => $now,
                'created_at' => $now,
            ]);

            if ($outboxInserted === false) {
                throw new RuntimeException(
                    'Unable to create indexing outbox event.'
                );
            }

            $replayModel = new KnowledgeJobReplayOperationModel();
            $replayInserted = $replayModel->insert([
                'operation_id' => $operationId,
                'operation_type' => 'INDEX_DOCUMENT',
                'job_id' => $jobId,
                'payload_hash' => hash('sha256', $payload),
                'status' => 'REQUESTED',
                'created_at' => $now,
            ]);

            if ($replayInserted === false) {
                throw new RuntimeException(
                    'Unable to create indexing replay operation.'
                );
            }

            $this->appendAuditEvent(
                $request,
                $jobId,
                (int) $generation['id'],
                'KNOWLEDGE_INDEXING_OPERATION_CREATED'
            );

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit indexing operation creation.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return [
            'status' => 'created',
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'job_id' => $jobId,
            'outbox_event_id' => $eventId,
        ];
    }

    private function validateRequest(array $request): void
    {
        $required = [
            'contract_version',
            'operation_id',
            'correlation_id',
            'organization_id',
            'generation_id',
            'document_id',
            'document_version_id',
            'expected_content_hash',
            'expected_byte_length',
            'embedding_model',
            'embedding_config_fingerprint',
            'chunker_config_fingerprint',
            'vector_config_fingerprint',
        ];

        foreach ($required as $field) {
            if (! array_key_exists($field, $request)
                || $request[$field] === null
                || $request[$field] === ''
            ) {
                throw new InvalidArgumentException(
                    'Indexing operation context is incomplete.'
                );
            }
        }

        if (($request['contract_version'] ?? null)
            !== self::CONTRACT_VERSION
        ) {
            throw new InvalidArgumentException(
                'Unsupported indexing operation contract.'
            );
        }

        if (preg_match(
            '/\A[a-f0-9]{64}\z/i',
            (string) $request['embedding_config_fingerprint']
        ) !== 1
            || preg_match(
                '/\A[a-f0-9]{64}\z/i',
                (string) $request['chunker_config_fingerprint']
            ) !== 1
            || preg_match(
                '/\A[a-f0-9]{64}\z/i',
                (string) $request['vector_config_fingerprint']
            ) !== 1
            || preg_match(
                '/\A[a-f0-9]{64}\z/i',
                (string) $request['expected_content_hash']
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Indexing operation hashes or fingerprints are invalid.'
            );
        }

        if (! is_numeric($request['document_id'])
            || ! is_numeric($request['document_version_id'])
            || ! is_numeric($request['expected_byte_length'])
            || (int) $request['expected_byte_length'] <= 0
        ) {
            throw new InvalidArgumentException(
                'Indexing operation identifiers are invalid.'
            );
        }
    }

    private function validateExistingIdentity(
        array $existing,
        array $request
    ): void {
        $generation = (new KnowledgeIndexGenerationModel())
            ->where('stable_id', (string) $request['generation_id'])
            ->first();

        if ($generation === null
            || (int) $existing['target_generation_id']
            !== (int) $generation['id']
        ) {
            throw new InvalidArgumentException(
                'Operation generation conflict.'
            );
        }

        $fields = [
            'correlation_id' => 'correlation_id',
            'organization_id' => 'organization_id',
            'contract_version' => 'contract_version',
            'expected_content_hash' => 'expected_content_hash',
            'expected_byte_length' => 'expected_byte_length',
            'embedding_model' => 'embedding_model',
            'embedding_config_fingerprint' => 'embedding_config_fingerprint',
            'chunker_config_fingerprint' => 'chunker_config_fingerprint',
            'vector_config_fingerprint' => 'vector_config_fingerprint',
        ];

        foreach ($fields as $column => $requestField) {
            $expected = (string) (
                $request[$requestField] ?? ''
            );
            if ($column === 'expected_byte_length') {
                if ((int) $existing[$column]
                    !== (int) $request[$requestField]
                ) {
                    throw new InvalidArgumentException(
                        'Operation identity conflict.'
                    );
                }
                continue;
            }

            if ((string) ($existing[$column] ?? '') !== $expected) {
                throw new InvalidArgumentException(
                    'Operation identity conflict.'
                );
            }
        }

        if ((int) $existing['document_id']
            !== (int) $request['document_id']
            || (int) $existing['document_version_id']
            !== (int) $request['document_version_id']
        ) {
            throw new InvalidArgumentException(
                'Operation document identity conflict.'
            );
        }

        if (array_key_exists('expected_chunk_count', $request)
            && $request['expected_chunk_count'] !== null
            && (int) ($existing['expected_chunk_count'] ?? 0)
            !== (int) $request['expected_chunk_count']
        ) {
            throw new InvalidArgumentException(
                'Operation expected chunk count conflict.'
            );
        }
    }

    private function validateGenerationConfiguration(
        array $generation,
        array $request
    ): void {
        if ((string) $request['embedding_model']
            !== (string) $generation['embedding_model']
            || (string) $request['embedding_config_fingerprint']
            !== (string) $generation['index_config_fingerprint']
            || (string) $request['chunker_config_fingerprint']
            !== (string) $generation['chunk_config_fingerprint']
        ) {
            throw new InvalidArgumentException(
                'Generation processing configuration mismatch.'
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
        if ((string) $request['vector_config_fingerprint']
            !== $vectorFingerprint
        ) {
            throw new InvalidArgumentException(
                'Vector configuration mismatch.'
            );
        }
    }

    private function operationPayload(
        array $request,
        int $jobId,
        string $generationDatabaseId
    ): array {
        return [
            'contract_version' => self::CONTRACT_VERSION,
            'operation_id' => (string) $request['operation_id'],
            'correlation_id' => (string) $request['correlation_id'],
            'organization_id' => (string) $request['organization_id'],
            'generation_id' => (string) $request['generation_id'],
            'generation_database_id' => $generationDatabaseId,
            'document_id' => (int) $request['document_id'],
            'document_version_id' => (int) $request['document_version_id'],
            'job_id' => $jobId,
            'expected_content_hash' => strtolower(
                (string) $request['expected_content_hash']
            ),
            'expected_byte_length' => (int) $request['expected_byte_length'],
            'expected_chunk_count' => $request['expected_chunk_count'] ?? null,
            'embedding_model' => (string) $request['embedding_model'],
            'embedding_config_fingerprint' => (string) $request['embedding_config_fingerprint'],
            'chunker_config_fingerprint' => (string) $request['chunker_config_fingerprint'],
            'vector_config_fingerprint' => (string) $request['vector_config_fingerprint'],
        ];
    }

    private function appendAuditEvent(
        array $request,
        int $jobId,
        int $generationId,
        string $eventType
    ): void {
        $inserted = (new KnowledgeAuditEventModel())->insert([
            'event_id' => $this->uuid(),
            'event_type' => $eventType,
            'actor_type' => 'SYSTEM',
            'actor_user_id' => null,
            'document_id' => (int) $request['document_id'],
            'document_version_id' => (int) $request['document_version_id'],
            'job_id' => $jobId,
            'generation_id' => $generationId,
            'operation_id' => (string) $request['operation_id'],
            'correlation_id' => (string) $request['correlation_id'],
            'new_state' => 'QUEUED',
            'metadata' => json_encode([
                'contract_version' => self::CONTRACT_VERSION,
                'organization_id' => $request['organization_id'],
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => 'SUCCESS',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append indexing operation audit.'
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
