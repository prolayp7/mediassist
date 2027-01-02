<?php

namespace App\Services;

use CodeIgniter\HTTP\{CURLRequest,ResponseInterface};
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

class KnowledgeIndexingExecutionClient
{
    private const CONTRACT_VERSION = '5f-p6a-v1';
    private const CREDENTIAL_BUNDLE_CONTRACT_VERSION = (
        '5f-p6e-pre-b-v1'
    );
    private const RESPONSE_CONTRACT_VERSION = '5f-p6e-a-v1';
    private const ENDPOINT_PATH = '/internal/v1/knowledge/indexing/execute';
    private const DEFAULT_P2_LEASE_SECONDS = 300;
    private const MAX_REQUEST_TIMEOUT_SECONDS = 270;
    private const MAX_EXECUTION_TIMEOUT_SECONDS = 180;
    private const MAX_SAFETY_MARGIN_SECONDS = 60;

    private DelegatedInternalTokenService $credentialIssuer;
    private CURLRequest $httpClient;
    private string $baseUrl;
    private float $connectTimeoutSeconds;
    private float $requestTimeoutSeconds;

    public function __construct(
        ?DelegatedInternalTokenService $credentialIssuer = null,
        ?CURLRequest $httpClient = null,
        ?string $baseUrl = null,
        mixed $connectTimeoutSeconds = null,
        mixed $requestTimeoutSeconds = null
    ) {
        $this->credentialIssuer = $credentialIssuer
            ?? \Config\Services::delegatedInternalToken();
        $this->baseUrl = self::normalizeBaseUrl(
            $baseUrl
                ?? (string) env(
                    'RAG_AI_SERVICE_BASE_URL',
                    'http://127.0.0.1:8002'
                )
        );
        $this->connectTimeoutSeconds = self::positiveTimeout(
            $connectTimeoutSeconds
                ?? env('RAG_AI_CONNECT_TIMEOUT_SECONDS', 5)
        );
        $this->requestTimeoutSeconds = self::positiveTimeout(
            $requestTimeoutSeconds
                ?? env('RAG_AI_REQUEST_TIMEOUT_SECONDS', 240)
        );
        $executionTimeoutSeconds = self::positiveTimeout(
            env('RAG_AI_EXECUTION_TIMEOUT_SECONDS', 180)
        );
        $safetyMarginSeconds = self::positiveTimeout(
            env('RAG_AI_EXECUTION_SAFETY_MARGIN_SECONDS', 30)
        );
        $resultTimeoutSeconds = self::positiveTimeout(
            env('MEDIASSIST_PHP_REQUEST_TIMEOUT_SECONDS', 30)
        );

        if (
            $this->connectTimeoutSeconds > $this->requestTimeoutSeconds
            || $this->requestTimeoutSeconds
                > self::MAX_REQUEST_TIMEOUT_SECONDS
            || $executionTimeoutSeconds
                > self::MAX_EXECUTION_TIMEOUT_SECONDS
            || $safetyMarginSeconds
                > self::MAX_SAFETY_MARGIN_SECONDS
            || $executionTimeoutSeconds
                < $resultTimeoutSeconds + $safetyMarginSeconds
            || $this->requestTimeoutSeconds
                < $executionTimeoutSeconds + $safetyMarginSeconds
            || $this->requestTimeoutSeconds + $safetyMarginSeconds
                > self::DEFAULT_P2_LEASE_SECONDS
        ) {
            throw new RuntimeException(
                'RAG AI service timeouts are invalid.'
            );
        }

        if ($httpClient !== null) {
            $this->httpClient = $httpClient;
        } else {
            $client = service('curlrequest', [], null, null, false);
            if (! $client instanceof CURLRequest) {
                throw new RuntimeException(
                    'Unable to initialize the RAG AI HTTP client.'
                );
            }
            $this->httpClient = $client;
        }
    }

    public function execute(
        array $operationRequest,
        string $collectionName,
        string $outboxEventId
    ): array {
        $request = $this->canonicalOperationRequest($operationRequest);
        if (
            trim($collectionName) === ''
            || trim($outboxEventId) === ''
        ) {
            throw new InvalidArgumentException(
                'Indexing execution context is incomplete.'
            );
        }

        $credentialContext = $request;
        $credentialContext['collection_name'] = $collectionName;
        $credentials = $this->credentialIssuer->issueCredentialBundle(
            $credentialContext,
            $request['operation_id'],
            $request['correlation_id'],
            $outboxEventId
        );
        $this->validateCredentialBundle($credentials, $request);

        try {
            $body = json_encode(
                [
                    'request' => $request,
                    'credentials' => $credentials,
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException) {
            throw new InvalidArgumentException(
                'Indexing execution request could not be serialized.'
            );
        }

        try {
            $response = $this->httpClient->request(
                'POST',
                $this->baseUrl . self::ENDPOINT_PATH,
                [
                    'headers' => [
                        'Accept' => 'application/json',
                        'Authorization' => (
                            'Bearer '
                            . $credentials['tokens']['index_execute']
                        ),
                        'Content-Type' => 'application/json',
                        'Content-Length' => (string) strlen($body),
                        'X-Correlation-ID' => $request['correlation_id'],
                    ],
                    'body' => $body,
                    'connect_timeout' => $this->connectTimeoutSeconds,
                    'timeout' => $this->requestTimeoutSeconds,
                    'verify' => true,
                    'allow_redirects' => false,
                    'http_errors' => false,
                ]
            );
        } catch (Throwable) {
            throw new KnowledgeIndexingExecutionException(
                'outcome_unknown',
                'PYTHON_EXECUTION_TRANSPORT_ERROR'
            );
        } finally {
            $this->httpClient->removeHeader('Authorization');
            $this->httpClient->setBody('');
        }

        try {
            return $this->validateResponse(
                $response,
                $request['operation_id'],
                $request['correlation_id']
            );
        } catch (KnowledgeIndexingExecutionException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new KnowledgeIndexingExecutionException(
                'outcome_unknown',
                'PYTHON_EXECUTION_RESPONSE_INVALID'
            );
        }
    }

    private function canonicalOperationRequest(array $request): array
    {
        $stringFields = [
            'contract_version',
            'operation_id',
            'correlation_id',
            'organization_id',
            'generation_id',
            'embedding_model',
            'embedding_config_fingerprint',
            'chunker_config_fingerprint',
            'vector_config_fingerprint',
        ];
        $canonical = [];
        foreach ($stringFields as $field) {
            $value = $request[$field] ?? null;
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException(
                    'Indexing operation context is incomplete.'
                );
            }
            $canonical[$field] = $value;
        }
        foreach (['operation_id', 'correlation_id'] as $field) {
            if (
                strlen($canonical[$field]) > 128
                || preg_match('/[\x00-\x1F\x7F]/', $canonical[$field]) === 1
            ) {
                throw new InvalidArgumentException(
                    'Indexing operation identifiers are invalid.'
                );
            }
        }

        if ($canonical['contract_version'] !== self::CONTRACT_VERSION) {
            throw new InvalidArgumentException(
                'Unsupported indexing operation contract.'
            );
        }

        $canonical['document_id'] = (string) self::positiveInteger(
            $request['document_id'] ?? null
        );
        $canonical['document_version_id'] = (string) self::positiveInteger(
            $request['document_version_id'] ?? null
        );
        $canonical['expected_content_hash'] = strtolower(
            (string) ($request['expected_content_hash'] ?? '')
        );
        if (
            preg_match(
                '/\A[a-f0-9]{64}\z/',
                $canonical['expected_content_hash']
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Indexing operation file identity is invalid.'
            );
        }

        $canonical['expected_byte_length'] = self::positiveInteger(
            $request['expected_byte_length'] ?? null
        );
        foreach ([
            'embedding_config_fingerprint',
            'chunker_config_fingerprint',
            'vector_config_fingerprint',
        ] as $field) {
            if (preg_match('/\A[a-f0-9]{64}\z/i', $canonical[$field]) !== 1) {
                throw new InvalidArgumentException(
                    'Indexing operation fingerprints are invalid.'
                );
            }
        }

        $canonical['expected_chunk_count'] = self::optionalCount(
            $request['expected_chunk_count'] ?? null
        );

        return [
            'contract_version' => $canonical['contract_version'],
            'operation_id' => $canonical['operation_id'],
            'correlation_id' => $canonical['correlation_id'],
            'organization_id' => $canonical['organization_id'],
            'generation_id' => $canonical['generation_id'],
            'document_id' => $canonical['document_id'],
            'document_version_id' => $canonical['document_version_id'],
            'expected_content_hash' => $canonical['expected_content_hash'],
            'expected_byte_length' => $canonical['expected_byte_length'],
            'expected_chunk_count' => $canonical['expected_chunk_count'],
            'embedding_model' => $canonical['embedding_model'],
            'embedding_config_fingerprint' => (
                $canonical['embedding_config_fingerprint']
            ),
            'chunker_config_fingerprint' => (
                $canonical['chunker_config_fingerprint']
            ),
            'vector_config_fingerprint' => (
                $canonical['vector_config_fingerprint']
            ),
        ];
    }

    private function validateCredentialBundle(
        mixed $credentials,
        array $request
    ): void {
        $expectedFields = [
            'contract_version',
            'operation_id',
            'correlation_id',
            'claim_context',
            'execution_attempt_uuid',
            'tokens',
        ];
        if (
            ! is_array($credentials)
            || array_diff($expectedFields, array_keys($credentials)) !== []
            || array_diff(array_keys($credentials), $expectedFields) !== []
            || ($credentials['contract_version'] ?? null)
                !== self::CREDENTIAL_BUNDLE_CONTRACT_VERSION
            || ($credentials['operation_id'] ?? null)
                !== $request['operation_id']
            || ($credentials['correlation_id'] ?? null)
                !== $request['correlation_id']
        ) {
            throw new RuntimeException(
                'Delegated indexing credentials are invalid.'
            );
        }
        if (
            ! is_string($credentials['execution_attempt_uuid'])
            || preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-'
                . '[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
                $credentials['execution_attempt_uuid']
            ) !== 1
        ) {
            throw new RuntimeException(
                'Delegated execution-attempt identity is invalid.'
            );
        }

        $claim = $credentials['claim_context'];
        $claimFields = [
            'outbox_event_id',
            'claim_owner',
            'fencing_token',
            'claim_attempt',
        ];
        if (
            ! is_array($claim)
            || array_diff($claimFields, array_keys($claim)) !== []
            || array_diff(array_keys($claim), $claimFields) !== []
            || ! is_string($claim['outbox_event_id'])
            || trim($claim['outbox_event_id']) === ''
            || ! is_string($claim['claim_owner'])
            || trim($claim['claim_owner']) === ''
            || strlen($claim['claim_owner']) > 191
            || ! is_int($claim['fencing_token'])
            || $claim['fencing_token'] <= 0
            || ! is_int($claim['claim_attempt'])
            || $claim['claim_attempt'] <= 0
        ) {
            throw new RuntimeException(
                'Delegated P2 claim credentials are invalid.'
            );
        }

        $tokens = $credentials['tokens'];
        $tokenFields = [
            'index_execute',
            'generation_verify',
            'file_read',
            'indexing_result',
            'execution_lifecycle',
        ];
        if (
            ! is_array($tokens)
            || array_diff($tokenFields, array_keys($tokens)) !== []
            || array_diff(array_keys($tokens), $tokenFields) !== []
        ) {
            throw new RuntimeException(
                'Delegated indexing tokens are invalid.'
            );
        }

        foreach ($tokenFields as $field) {
            if (
                ! is_string($tokens[$field])
                || trim($tokens[$field]) === ''
                || preg_match('/[\r\n]/', $tokens[$field]) === 1
            ) {
                throw new RuntimeException(
                    'Delegated indexing tokens are invalid.'
                );
            }
        }
    }

    private function validateResponse(
        ResponseInterface $response,
        string $operationId,
        string $correlationId
    ): array {
        $statusCode = $response->getStatusCode();
        try {
            $decoded = json_decode(
                $response->getBody(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new KnowledgeIndexingExecutionException(
                'outcome_unknown',
                'PYTHON_EXECUTION_RESPONSE_INVALID',
                $statusCode
            );
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new KnowledgeIndexingExecutionException(
                'outcome_unknown',
                'PYTHON_EXECUTION_RESPONSE_INVALID',
                $statusCode
            );
        }

        if ($statusCode === 200) {
            return $this->validateSuccessResponse(
                $decoded,
                $operationId,
                $correlationId
            );
        }

        return $this->validateErrorResponse(
            $decoded,
            $statusCode,
            $operationId,
            $correlationId
        );
    }

    private function validateSuccessResponse(
        array $response,
        string $operationId,
        string $correlationId
    ): array {
        $data = $response['data'] ?? null;
        if (
            ($response['success'] ?? null) !== true
            || ! is_array($data)
            || array_is_list($data)
            || ($data['contract_version'] ?? null)
                !== self::RESPONSE_CONTRACT_VERSION
            || ! $this->matchesIdentity(
                $data,
                $operationId,
                $correlationId
            )
        ) {
            throw new KnowledgeIndexingExecutionException(
                'outcome_unknown',
                'PYTHON_EXECUTION_RESPONSE_INVALID',
                200
            );
        }

        $outcome = $data['outcome'] ?? null;
        $resultStatus = $data['result_status'] ?? null;
        if (
            ($outcome === 'completed' && $resultStatus === 'completed')
            || (
                $outcome === 'failure_accepted'
                && $resultStatus === 'failed'
            )
        ) {
            return [
                'contract_version' => self::RESPONSE_CONTRACT_VERSION,
                'outcome' => $outcome,
                'operation_id' => $operationId,
                'correlation_id' => $correlationId,
                'result_status' => $resultStatus,
            ];
        }

        throw new KnowledgeIndexingExecutionException(
            'outcome_unknown',
            'PYTHON_EXECUTION_RESPONSE_INVALID',
            200
        );
    }

    private function validateErrorResponse(
        array $response,
        int $statusCode,
        string $operationId,
        string $correlationId
    ): never {
        $statusOutcomes = [
            401 => ['authorization_rejected'],
            403 => ['authorization_rejected'],
            422 => ['request_rejected'],
            502 => ['execution_error'],
            503 => ['execution_error', 'outcome_unknown'],
        ];
        $allowedOutcomes = $statusOutcomes[$statusCode] ?? [];
        $error = $response['error'] ?? null;
        $data = $response['data'] ?? null;

        if (
            $allowedOutcomes === []
            || ($response['success'] ?? null) !== false
            || ! is_array($error)
            || array_is_list($error)
            || ! is_string($error['code'] ?? null)
            || preg_match('/\A[A-Z0-9_]{1,100}\z/', $error['code']) !== 1
            || ! is_string($error['message'] ?? null)
            || trim($error['message']) === ''
            || ! is_array($data)
            || array_is_list($data)
            || ($data['contract_version'] ?? null)
                !== self::RESPONSE_CONTRACT_VERSION
            || ! in_array($data['outcome'] ?? null, $allowedOutcomes, true)
            || ! $this->matchesIdentity(
                $data,
                $operationId,
                $correlationId
            )
        ) {
            throw new KnowledgeIndexingExecutionException(
                'outcome_unknown',
                'PYTHON_EXECUTION_RESPONSE_UNCONFIRMED',
                $statusCode
            );
        }

        $outcome = $data['outcome'];
        throw new KnowledgeIndexingExecutionException(
            $outcome,
            $error['code'],
            $statusCode
        );
    }

    private function matchesIdentity(
        array $data,
        string $operationId,
        string $correlationId
    ): bool {
        return ($data['operation_id'] ?? null) === $operationId
            && ($data['correlation_id'] ?? null) === $correlationId;
    }

    private static function positiveInteger(mixed $value): int
    {
        $number = self::integerValue($value);
        if ($number === null || $number <= 0) {
            throw new InvalidArgumentException(
                'Indexing operation integer fields are invalid.'
            );
        }

        return $number;
    }

    private static function optionalCount(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $count = self::integerValue($value);
        if ($count === null || $count < 0) {
            throw new InvalidArgumentException(
                'Indexing expected chunk count is invalid.'
            );
        }

        return $count;
    }

    private static function integerValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (
            ! is_string($value)
            || preg_match('/\A[0-9]+\z/', $value) !== 1
        ) {
            return null;
        }

        $normalized = ltrim($value, '0');
        $normalized = $normalized === '' ? '0' : $normalized;
        $maximum = (string) PHP_INT_MAX;
        if (
            strlen($normalized) > strlen($maximum)
            || (
                strlen($normalized) === strlen($maximum)
                && strcmp($normalized, $maximum) > 0
            )
        ) {
            return null;
        }

        return (int) $normalized;
    }

    private static function positiveTimeout(mixed $value): float
    {
        if (! is_numeric($value)) {
            throw new RuntimeException(
                'RAG AI service timeouts are invalid.'
            );
        }

        $timeout = (float) $value;
        if (! is_finite($timeout) || $timeout <= 0) {
            throw new RuntimeException(
                'RAG AI service timeouts are invalid.'
            );
        }

        return $timeout;
    }

    private static function normalizeBaseUrl(string $baseUrl): string
    {
        $baseUrl = trim($baseUrl);
        $parts = parse_url($baseUrl);
        if (
            ! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            throw new RuntimeException(
                'RAG AI service URL is invalid.'
            );
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException(
                'RAG AI service URL must use HTTP or HTTPS.'
            );
        }

        if ($scheme === 'http' && ! self::isLoopbackHost($host)) {
            throw new RuntimeException(
                'RAG AI service URL must use HTTPS unless it targets loopback.'
            );
        }

        return rtrim($baseUrl, '/');
    }

    private static function isLoopbackHost(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }

        if (
            filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        ) {
            return str_starts_with($host, '127.');
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && inet_pton($host) === inet_pton('::1');
    }
}
