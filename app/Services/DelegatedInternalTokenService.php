<?php

namespace App\Services;

use App\Models\KnowledgeIngestionOutboxModel;
use Firebase\JWT\JWT;
use InvalidArgumentException;
use RuntimeException;

class DelegatedInternalTokenService
{
    private const ALGORITHM = 'EdDSA';
    private const TOKEN_TYPE = 'knowledge';
    private const CREDENTIAL_BUNDLE_CONTRACT_VERSION = (
        '5f-p6e-pre-b-v1'
    );

    private string $issuer;
    private string $subject;
    private string $privateKey;
    private string $keyId;
    private int $ttl;
    private int $leeway;
    private ?KnowledgeIngestionOutboxModel $outboxModel;

    public function __construct(
        ?string $issuer = null,
        ?string $subject = null,
        ?string $privateKey = null,
        ?string $keyId = null,
        ?int $ttl = null,
        ?int $leeway = null,
        ?KnowledgeIngestionOutboxModel $outboxModel = null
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
        $this->outboxModel = $outboxModel;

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

        $expectedAudience = $this->audienceForScope($scope);
        if ($audience !== $expectedAudience) {
            throw new InvalidArgumentException(
                'Delegated token scope and audience do not match.'
            );
        }

        $context = $this->contextForScope($scope, $context);
        if (
            array_key_exists('operation_id', $context)
            && $context['operation_id'] !== $operationId
        ) {
            throw new InvalidArgumentException(
                'Delegated token operation context does not match.'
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
            'context' => $context,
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
        string $correlationId,
        string $outboxEventId
    ): array {
        $required = [
            'contract_version',
            'operation_id',
            'correlation_id',
            'organization_id',
            'generation_id',
            'document_id',
            'document_version_id',
            'collection_name',
            'expected_content_hash',
            'expected_byte_length',
            'embedding_config_fingerprint',
            'chunker_config_fingerprint',
            'vector_config_fingerprint',
        ];
        foreach ($required as $field) {
            if (! array_key_exists($field, $context)) {
                throw new InvalidArgumentException(
                    'Credential bundle context is incomplete.'
                );
            }
        }

        if (
            $context['contract_version'] !== '5f-p6a-v1'
            || ! is_string($context['operation_id'])
            || $context['operation_id'] !== $operationId
            || ! is_string($context['correlation_id'])
            || $context['correlation_id'] !== $correlationId
            || trim($operationId) === ''
            || trim($correlationId) === ''
            || trim($outboxEventId) === ''
            || ! is_int($context['expected_byte_length'])
            || $context['expected_byte_length'] <= 0
        ) {
            throw new InvalidArgumentException(
                'Credential bundle context is incomplete.'
            );
        }

        $operationContext = [
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'organization_id' => (string) $context['organization_id'],
            'generation_id' => (string) $context['generation_id'],
            'document_id' => (string) $context['document_id'],
            'document_version_id' => (string) $context['document_version_id'],
            'collection_name' => (string) $context['collection_name'],
            'expected_sha256' => strtolower(
                (string) $context['expected_content_hash']
            ),
            'expected_length' => $context['expected_byte_length'],
            'embedding_config_fingerprint' => (string) (
                $context['embedding_config_fingerprint']
            ),
            'chunker_config_fingerprint' => (string) (
                $context['chunker_config_fingerprint']
            ),
            'vector_config_fingerprint' => (string) (
                $context['vector_config_fingerprint']
            ),
        ];
        foreach ($operationContext as $field => $value) {
            if (
                $field !== 'expected_length'
                && (! is_string($value) || trim($value) === '')
            ) {
                throw new InvalidArgumentException(
                    'Credential bundle context is incomplete.'
                );
            }
        }
        if (
            preg_match(
                '/\A[a-f0-9]{64}\z/',
                $operationContext['expected_sha256']
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Credential bundle file identity is invalid.'
            );
        }

        $outboxModel = $this->outboxModel
            ?? new KnowledgeIngestionOutboxModel();
        $claimContext = $outboxModel->findActiveClaimContext(
            $outboxEventId,
            $operationId,
            $correlationId,
            $operationContext
        );
        if (
            $claimContext === null
            || ($claimContext['outbox_event_id'] ?? null)
                !== $outboxEventId
            || array_diff(
                [
                    'outbox_event_id',
                    'claim_owner',
                    'fencing_token',
                    'claim_attempt',
                    'execution_attempt_uuid',
                ],
                array_keys($claimContext)
            ) !== []
            || array_diff(
                array_keys($claimContext),
                [
                    'outbox_event_id',
                    'claim_owner',
                    'fencing_token',
                    'claim_attempt',
                    'execution_attempt_uuid',
                ]
            ) !== []
        ) {
            throw new InvalidArgumentException(
                'The matching P2 claim is not active.'
            );
        }
        $executionAttemptUuid = (string) (
            $claimContext['execution_attempt_uuid']
        );
        if (
            preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-'
                . '[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
                $executionAttemptUuid
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'The active execution attempt identity is invalid.'
            );
        }
        unset($claimContext['execution_attempt_uuid']);

        $fileContext = [
            'organization_id' => $operationContext['organization_id'],
            'document_id' => $operationContext['document_id'],
            'document_version_id' => (
                $operationContext['document_version_id']
            ),
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'expected_sha256' => $operationContext['expected_sha256'],
            'expected_length' => $operationContext['expected_length'],
        ];
        $generationContext = [
            'organization_id' => $operationContext['organization_id'],
            'generation_id' => $operationContext['generation_id'],
            'document_id' => $operationContext['document_id'],
            'document_version_id' => (
                $operationContext['document_version_id']
            ),
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'expected_sha256' => $operationContext['expected_sha256'],
            'expected_length' => $operationContext['expected_length'],
            'embedding_config_fingerprint' => (
                $operationContext['embedding_config_fingerprint']
            ),
            'chunking_config_fingerprint' => (
                $operationContext['chunker_config_fingerprint']
            ),
            'vector_config_fingerprint' => (
                $operationContext['vector_config_fingerprint']
            ),
        ];
        $indexExecuteContext = array_merge(
            $generationContext,
            $claimContext
        );
        $resultContext = [
            'organization_id' => $operationContext['organization_id'],
            'generation_id' => $operationContext['generation_id'],
            'collection_name' => $operationContext['collection_name'],
            'document_id' => $operationContext['document_id'],
            'document_version_id' => (
                $operationContext['document_version_id']
            ),
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'expected_sha256' => $operationContext['expected_sha256'],
            'embedding_config_fingerprint' => (
                $operationContext['embedding_config_fingerprint']
            ),
            'chunker_config_fingerprint' => (
                $operationContext['chunker_config_fingerprint']
            ),
            'vector_config_fingerprint' => (
                $operationContext['vector_config_fingerprint']
            ),
        ];
        $resultContext = array_merge($resultContext, $claimContext);
        $lifecycleContext = [
            'organization_id' => $operationContext['organization_id'],
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'execution_attempt_uuid' => $executionAttemptUuid,
        ];
        $lifecycleContext = array_merge(
            $lifecycleContext,
            $claimContext
        );

        $bundle = [
            'contract_version' => self::CREDENTIAL_BUNDLE_CONTRACT_VERSION,
            'operation_id' => $operationId,
            'correlation_id' => $correlationId,
            'claim_context' => $claimContext,
            'execution_attempt_uuid' => $executionAttemptUuid,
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
                'execution_lifecycle' => $this->issue(
                    'mediassist-ai-rag-indexing-lifecycle',
                    'knowledge:indexing:lifecycle',
                    $operationId,
                    $lifecycleContext
                ),
            ],
        ];

        if (! $outboxModel->reserveClaimCredentialIssuance(
            $outboxEventId,
            $operationId,
            $correlationId,
            $claimContext
        )) {
            throw new InvalidArgumentException(
                'The matching P2 execution attempt is no longer issuable.'
            );
        }

        return $bundle;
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
                'operation_id' => $operationId,
                'correlation_id' => $correlationId,
            ]
        );
    }

    private function audienceForScope(string $scope): string
    {
        $audiences = [
            'knowledge:query' => 'mediassist-ai-rag-query',
            'knowledge:query:staff' => 'mediassist-ai-rag-query',
            'knowledge:ingest:status' => 'mediassist-ai-rag-status',
            'knowledge:file:read' => 'mediassist-ai-rag-file',
            'knowledge:generation:verify' => 'mediassist-ai-rag-generation',
            'knowledge:indexing:result' => (
                'mediassist-ai-rag-indexing-result'
            ),
            'knowledge:indexing:lifecycle' => (
                'mediassist-ai-rag-indexing-lifecycle'
            ),
            'knowledge:index:execute' => (
                'mediassist-ai-rag-index-execute'
            ),
        ];
        if (! isset($audiences[$scope])) {
            throw new InvalidArgumentException(
                'Delegated token scope is not supported.'
            );
        }

        return $audiences[$scope];
    }

    private function contextForScope(
        string $scope,
        array $context
    ): array {
        $fields = [
            'knowledge:query' => [],
            'knowledge:query:staff' => [],
            'knowledge:ingest:status' => [
                'organization_id',
                'operation_id',
                'correlation_id',
            ],
            'knowledge:file:read' => [
                'organization_id',
                'document_id',
                'document_version_id',
                'operation_id',
                'correlation_id',
                'expected_sha256',
                'expected_length',
            ],
            'knowledge:generation:verify' => [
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
            ],
            'knowledge:index:execute' => [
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
                'outbox_event_id',
                'claim_owner',
                'fencing_token',
                'claim_attempt',
            ],
            'knowledge:indexing:result' => [
                'organization_id',
                'generation_id',
                'collection_name',
                'document_id',
                'document_version_id',
                'operation_id',
                'correlation_id',
                'expected_sha256',
                'embedding_config_fingerprint',
                'chunker_config_fingerprint',
                'vector_config_fingerprint',
                'outbox_event_id',
                'claim_owner',
                'fencing_token',
                'claim_attempt',
            ],
            'knowledge:indexing:lifecycle' => [
                'organization_id',
                'operation_id',
                'correlation_id',
                'execution_attempt_uuid',
                'outbox_event_id',
                'claim_owner',
                'fencing_token',
                'claim_attempt',
            ],
        ][$scope] ?? null;

        if (
            $fields === null
            || array_diff($fields, array_keys($context)) !== []
            || array_diff(array_keys($context), $fields) !== []
        ) {
            throw new InvalidArgumentException(
                'Delegated token context does not match its scope.'
            );
        }

        $integerFields = [
            'expected_length',
            'fencing_token',
            'claim_attempt',
        ];
        foreach ($fields as $field) {
            if (in_array($field, $integerFields, true)) {
                if (
                    ! is_int($context[$field])
                    || $context[$field] <= 0
                ) {
                    throw new InvalidArgumentException(
                        'Delegated token context contains an invalid integer.'
                    );
                }
                continue;
            }

            if (
                ! is_string($context[$field])
                || trim($context[$field]) === ''
            ) {
                throw new InvalidArgumentException(
                    'Delegated token context contains an invalid value.'
                );
            }
        }

        if (
            isset($context['expected_sha256'])
            && preg_match(
                '/\A[a-f0-9]{64}\z/',
                $context['expected_sha256']
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Delegated token file hash is invalid.'
            );
        }

        if (
            isset($context['outbox_event_id'])
            && preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
                $context['outbox_event_id']
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Delegated token claim event identifier is invalid.'
            );
        }

        if (
            isset($context['claim_owner'])
            && strlen($context['claim_owner']) > 191
        ) {
            throw new InvalidArgumentException(
                'Delegated token claim owner is invalid.'
            );
        }

        return $context;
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

        $this->privateKey = JWT::urlsafeB64Encode($privateKey);
    }
}
