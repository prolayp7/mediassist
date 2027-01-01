<?php

namespace App\Services;

use App\Models\KnowledgeIndexGenerationModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;

class KnowledgeGenerationAuthorizationService
{
    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function authorize(array $context): array
    {
        $required = [
            'organization_id',
            'generation_id',
            'document_id',
            'document_version_id',
            'operation_id',
            'correlation_id',
            'expected_sha256',
            'expected_length',
            'embedding_config_fingerprint',
            'chunking_config_fingerprint',
            'vector_config_fingerprint',
        ];
        foreach ($required as $field) {
            if (! array_key_exists($field, $context)
                || $context[$field] === null
                || $context[$field] === ''
            ) {
                throw new InvalidArgumentException(
                    'Generation authorization context is incomplete.'
                );
            }
        }

        $organizationId = trim(
            (string) env('RAG_INTERNAL_ORGANIZATION_ID', 'mediassist')
        );
        if ((string) $context['organization_id'] !== $organizationId) {
            throw new InvalidArgumentException(
                'Organization authorization failed.'
            );
        }

        $generation = (new KnowledgeIndexGenerationModel())
            ->where('stable_id', (string) $context['generation_id'])
            ->first();

        if ($generation === null) {
            throw new InvalidArgumentException(
                'Generation was not found.'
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

        $scopeKey = (string) $generation['scope_key'];
        if (! str_contains(
            $scopeKey,
            ':general'
        ) && ! str_contains(
            $scopeKey,
            ':staff'
        )) {
            throw new InvalidArgumentException(
                'Generation scope is invalid.'
            );
        }

        if (array_key_exists('collection_name', $context)
            && $context['collection_name'] !== ''
            && (string) $context['collection_name']
                !== (string) $generation['collection_id']
        ) {
            throw new InvalidArgumentException(
                'Collection authorization failed.'
            );
        }

        $documentVersion = $this->db->table(
            'knowledge_document_versions'
        )
            ->where('id', (int) $context['document_version_id'])
            ->where(
                'document_id',
                (int) $context['document_id']
            )
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        if ($documentVersion === null) {
            throw new InvalidArgumentException(
                'Document version was not found.'
            );
        }

        $document = $this->db->table('knowledge_documents')
            ->where('id', (int) $context['document_id'])
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        if ($document === null) {
            throw new InvalidArgumentException(
                'Document was not found.'
            );
        }

        $approval = $this->db->table('knowledge_approval_events')
            ->where('generation_id', (int) $generation['id'])
            ->where('document_id', (int) $context['document_id'])
            ->where(
                'document_version_id',
                (int) $context['document_version_id']
            )
            ->where('decision', 'approved')
            ->get()
            ->getRowArray();

        if ($approval === null) {
            throw new InvalidArgumentException(
                'Document version is not authorized for generation.'
            );
        }

        $hash = strtolower(
            (string) ($context['expected_sha256'] ?? '')
        );
        if ($hash === ''
            || preg_match('/\A[a-f0-9]{64}\z/i', $hash) !== 1
        ) {
            throw new InvalidArgumentException(
                'Expected document content hash is missing.'
            );
        }

        if ($hash !== strtolower(
                (string) $documentVersion['sha256']
            )
        ) {
            throw new InvalidArgumentException(
                'Document content hash mismatch.'
            );
        }

        $expectedLength = (int) (
            $context['expected_length'] ?? 0
        );
        if ($expectedLength <= 0
            || $expectedLength
            !== (int) $documentVersion['file_size']
        ) {
            throw new InvalidArgumentException(
                'Document content length mismatch.'
            );
        }

        if ((string) $context['embedding_config_fingerprint']
            !== (string) $generation['index_config_fingerprint']
        ) {
            throw new InvalidArgumentException(
                'Embedding configuration fingerprint mismatch.'
            );
        }

        if ((string) $context['chunking_config_fingerprint']
            !== (string) $generation['chunk_config_fingerprint']
        ) {
            throw new InvalidArgumentException(
                'Chunking configuration fingerprint mismatch.'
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

        if ((string) $context['vector_config_fingerprint']
            !== $vectorFingerprint
        ) {
            throw new InvalidArgumentException(
                'Vector configuration fingerprint mismatch.'
            );
        }

        $expiresAt = date(
            'Y-m-d H:i:s',
            time() + 300
        );

        return [
            'authorization_decision' => 'authorized',
            'organization_id' => $organizationId,
            'generation_id' => (string) $generation['stable_id'],
            'authorized_collection_id' => (string) $generation['collection_id'],
            'document_id' => (string) $context['document_id'],
            'document_version_id' => (string) $context['document_version_id'],
            'expected_sha256' => strtolower(
                (string) $documentVersion['sha256']
            ),
            'expected_length' => (int) $documentVersion['file_size'],
            'expected_operation_id' => (string) $context['operation_id'],
            'permitted_embedding_config_fingerprint' => (string) $generation['index_config_fingerprint'],
            'permitted_chunking_config_fingerprint' => (string) $generation['chunk_config_fingerprint'],
            'permitted_vector_config_fingerprint' => $vectorFingerprint,
            'generation_state' => (string) $generation['lifecycle_status'],
            'authorization_contract_version' => '5f-p4-v1',
            'expires_at' => $expiresAt,
        ];
    }
}
