<?php

namespace App\Services;

use Firebase\JWT\JWT;
use InvalidArgumentException;
use RuntimeException;

class DelegatedInternalTokenService
{
    private const ALGORITHM = 'EdDSA';
    private const TOKEN_TYPE = 'knowledge';

    private string $issuer;
    private string $subject;
    private string $privateKey;
    private string $keyId;
    private int $ttl;
    private int $leeway;

    public function __construct(
        ?string $issuer = null,
        ?string $subject = null,
        ?string $privateKey = null,
        ?string $keyId = null,
        ?int $ttl = null,
        ?int $leeway = null
    ) {
        $this->issuer = $issuer
            ?? (string) env('RAG_DELEGATED_ISSUER', '');
        $this->subject = $subject
            ?? (string) env('RAG_DELEGATED_SUBJECT', '');
        $this->privateKey = $privateKey
            ?? (string) env('RAG_DELEGATED_PRIVATE_KEY', '');
        $this->keyId = $keyId
            ?? (string) env('RAG_DELEGATED_KEY_ID', '');
        $this->ttl = $ttl
            ?? (int) env('RAG_DELEGATED_TOKEN_TTL', 300);
        $this->leeway = $leeway
            ?? (int) env('RAG_DELEGATED_CLOCK_SKEW', 60);

        $this->validateConfiguration();
    }

    public function issue(
        string $audience,
        string $scope,
        string $operationId,
        array $context = []
    ): string {
        $audience = trim($audience);
        $scope = trim($scope);
        $operationId = trim($operationId);

        if (
            $audience === ''
            || $scope === ''
            || $operationId === ''
        ) {
            throw new InvalidArgumentException(
                'Delegated token parameters are required.'
            );
        }

        $now = time();
        $payload = [
            'iss' => $this->issuer,
            'sub' => $this->subject,
            'aud' => $audience,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $this->ttl,
            'jti' => bin2hex(random_bytes(16)),
            'scope' => [$scope],
            'token_type' => self::TOKEN_TYPE,
            'operation_id' => $operationId,
            'context' => $this->sanitizeContext($context),
            'roles' => [],
            'permission_version' => 1,
            'user_status' => 'active',
        ];

        return JWT::encode(
            $payload,
            $this->privateKey,
            self::ALGORITHM,
            $this->keyId,
            [
                'typ' => 'JWT',
            ]
        );
    }

    public function issueCredentialBundle(
        array $context,
        string $operationId,
        string $correlationId
    ): array {
        $baseContext = [
            'organization_id' => (string) (
                $context['organization_id'] ?? ''
            ),
            'generation_id' => (string) (
                $context['generation_id'] ?? ''
            ),
            'document_id' => (string) (
                $context['document_id'] ?? ''
            ),
            'document_version_id' => (string) (
                $context['document_version_id'] ?? ''
            ),
            'collection_name' => (string) (
                $context['collection_name'] ?? ''
            ),
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
        ];

        if ($operationId === ''
            || $correlationId === ''
            || (string) ($context['organization_id'] ?? '') === ''
            || (string) ($context['generation_id'] ?? '') === ''
            || (string) ($context['document_id'] ?? '') === ''
            || (string) ($context['document_version_id'] ?? '') === ''
            || (string) ($context['collection_name'] ?? '') === ''
        ) {
            throw new InvalidArgumentException(
                'Credential bundle context is incomplete.'
            );
        }

        $fileContext = array_merge($baseContext, [
            'expected_sha256' => (string) (
                $context['expected_sha256'] ?? ''
            ),
            'expected_length' => (int) (
                $context['expected_length'] ?? 0
            ),
        ]);
        $generationContext = array_merge($baseContext, [
            'embedding_config_fingerprint' => (string) (
                $context['embedding_config_fingerprint'] ?? ''
            ),
            'chunking_config_fingerprint' => (string) (
                $context['chunking_config_fingerprint'] ?? ''
            ),
            'vector_config_fingerprint' => (string) (
                $context['vector_config_fingerprint'] ?? ''
            ),
        ]);
        $indexExecuteContext = array_merge($baseContext, [
            'expected_sha256' => (string) (
                $context['expected_sha256'] ?? ''
            ),
            'expected_length' => (int) (
                $context['expected_length'] ?? 0
            ),
            'embedding_config_fingerprint' => (string) (
                $context['embedding_config_fingerprint'] ?? ''
            ),
            'chunking_config_fingerprint' => (string) (
                $context['chunking_config_fingerprint'] ?? ''
            ),
            'vector_config_fingerprint' => (string) (
                $context['vector_config_fingerprint'] ?? ''
            ),
        ]);
        $resultContext = array_merge($baseContext, [
            'embedding_config_fingerprint' => (string) (
                $context['embedding_config_fingerprint'] ?? ''
            ),
            'chunker_config_fingerprint' => (string) (
                $context['chunker_config_fingerprint'] ?? ''
            ),
            'vector_config_fingerprint' => (string) (
                $context['vector_config_fingerprint'] ?? ''
            ),
            'indexing_result_status' => (string) (
                $context['indexing_result_status'] ?? ''
            ),
        ]);

        return [
            'contract_version' => '5f-p6a-v1',
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'tokens' => [
                'index_execute' => $this->issue(
                    'mediassist-ai-rag-index-execute',
                    'knowledge:index:execute',
                    $operationId,
                    $indexExecuteContext
                ),
                'generation_verify' => $this->issue(
                    'mediassist-ai-rag-generation',
                    'knowledge:generation:verify',
                    $operationId,
                    $generationContext
                ),
                'file_read' => $this->issue(
                    'mediassist-ai-rag-file',
                    'knowledge:file:read',
                    $operationId,
                    $fileContext
                ),
                'indexing_result' => $this->issue(
                    'mediassist-ai-rag-indexing-result',
                    'knowledge:indexing:result',
                    $operationId,
                    $resultContext
                ),
            ],
        ];
    }

    public function issueStatusToken(
        string $operationId,
        string $correlationId,
        ?string $organizationId = null
    ): string {
        $organizationId = $organizationId
            ?: (string) env(
                'RAG_INTERNAL_ORGANIZATION_ID',
                'mediassist'
            );

        if (
            trim($operationId) === ''
            || trim($correlationId) === ''
            || trim($organizationId) === ''
        ) {
            throw new InvalidArgumentException(
                'Status token context is incomplete.'
            );
        }

        return $this->issue(
            'mediassist-ai-rag-status',
            'knowledge:ingest:status',
            $operationId,
            [
                'organization_id' => $organizationId,
                'correlation_id' => $correlationId,
            ]
        );
    }

    private function sanitizeContext(array $context): array
    {
        $allowed = [
            'organization_id',
            'document_id',
            'document_version_id',
            'generation_id',
            'collection_name',
            'correlation_id',
            'expected_sha256',
            'expected_length',
            'indexing_result_status',
            'chunking_config_fingerprint',
            'embedding_config_fingerprint',
            'vector_config_fingerprint',
        ];

        return array_intersect_key($context, array_flip($allowed));
    }

    private function validateConfiguration(): void
    {
        if (
            $this->issuer === ''
            || $this->subject === ''
            || $this->privateKey === ''
            || $this->keyId === ''
            || $this->ttl <= 0
            || $this->leeway < 0
            || ! extension_loaded('sodium')
        ) {
            throw new RuntimeException(
                'Delegated internal authentication is not configured.'
            );
        }

        $privateKey = base64_decode($this->privateKey, true);
        if (
            $privateKey === false
            || strlen($privateKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
        ) {
            throw new RuntimeException(
                'Delegated signing key is invalid.'
            );
        }
    }
}
