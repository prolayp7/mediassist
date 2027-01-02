<?php

namespace Tests\App\Services;

use App\Services\DelegatedInternalTokenService;
use App\Services\KnowledgeIndexingExecutionClient;
use App\Services\KnowledgeIndexingExecutionException;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use RuntimeException;

/**
 * @internal
 */
final class KnowledgeIndexingExecutionClientTest extends CIUnitTestCase
{
    private const OPERATION_ID = (
        '11111111-1111-4111-8111-111111111111'
    );
    private const CORRELATION_ID = (
        '22222222-2222-4222-8222-222222222222'
    );
    private const OUTBOX_EVENT_ID = (
        '33333333-3333-4333-8333-333333333333'
    );
    private const EXECUTION_ATTEMPT_UUID = (
        'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
    );
    private const EXECUTE_TOKEN = 'synthetic-index-execute-token';

    public function testPostsCanonicalRequestAndAcceptsCompletedResponse(): void
    {
        $response = $this->successResponse('completed', 'completed');
        $client = $this->createClient(
            200,
            json_encode($response, JSON_THROW_ON_ERROR)
        );

        $result = $client->execute(
            $this->operationRequest(),
            'rag_collection',
            self::OUTBOX_EVENT_ID
        );

        $this->assertSame([
            'contract_version' => '5f-p6e-a-v1',
            'outcome' => 'completed',
            'operation_id' => self::OPERATION_ID,
            'correlation_id' => self::CORRELATION_ID,
            'result_status' => 'completed',
        ], $result);
    }

    public function testReturnsFailureAcceptedOnlyForMatchingFailedResult(): void
    {
        $client = $this->createClient(
            200,
            json_encode(
                $this->successResponse('failure_accepted', 'failed'),
                JSON_THROW_ON_ERROR
            )
        );

        $result = $client->execute(
            $this->operationRequest(),
            'rag_collection',
            self::OUTBOX_EVENT_ID
        );

        $this->assertSame('failure_accepted', $result['outcome']);
        $this->assertSame('failed', $result['result_status']);
    }

    public function testTimeoutProducesAnUnconfirmedOutcomeWithoutLeakingCause(): void
    {
        $client = $this->createClient(
            null,
            null,
            new RuntimeException(
                'Request timed out with Bearer ' . self::EXECUTE_TOKEN
            )
        );

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('outcome_unknown', $exception->outcome);
        $this->assertSame(
            'PYTHON_EXECUTION_TRANSPORT_ERROR',
            $exception->errorCode
        );
        $this->assertStringNotContainsString(
            self::EXECUTE_TOKEN,
            $exception->getMessage()
        );
        $this->assertNull($exception->getPrevious());
    }

    public function testConnectionFailureProducesAnUnconfirmedOutcome(): void
    {
        $client = $this->createClient(
            null,
            null,
            new RuntimeException('Connection refused.')
        );

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('outcome_unknown', $exception->outcome);
        $this->assertSame(
            'PYTHON_EXECUTION_TRANSPORT_ERROR',
            $exception->errorCode
        );
    }

    public function testMalformedResponseProducesAnUnconfirmedOutcome(): void
    {
        $client = $this->createClient(200, '{not-json');

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('outcome_unknown', $exception->outcome);
        $this->assertSame(
            'PYTHON_EXECUTION_RESPONSE_INVALID',
            $exception->errorCode
        );
    }

    public function testOperationIdentityMismatchIsUnconfirmed(): void
    {
        $response = $this->successResponse('completed', 'completed');
        $response['data']['operation_id'] = (
            '44444444-4444-4444-8444-444444444444'
        );
        $client = $this->createClient(
            200,
            json_encode($response, JSON_THROW_ON_ERROR)
        );

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('outcome_unknown', $exception->outcome);
    }

    public function testCorrelationIdentityMismatchIsUnconfirmed(): void
    {
        $response = $this->successResponse('completed', 'completed');
        $response['data']['correlation_id'] = (
            '55555555-5555-4555-8555-555555555555'
        );
        $client = $this->createClient(
            200,
            json_encode($response, JSON_THROW_ON_ERROR)
        );

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('outcome_unknown', $exception->outcome);
    }

    public function testUnexpectedHttpStatusIsUnconfirmed(): void
    {
        $client = $this->createClient(500, '{"success":false}');

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('outcome_unknown', $exception->outcome);
        $this->assertSame(500, $exception->httpStatus);
    }

    public function testExplicitExecutionErrorFromPythonRemainsDistinct(): void
    {
        $response = [
            'success' => false,
            'error' => [
                'code' => 'AUTHENTICATION_UNAVAILABLE',
                'message' => 'Internal delegated authentication is unavailable.',
            ],
            'data' => [
                'contract_version' => '5f-p6e-a-v1',
                'outcome' => 'execution_error',
                'operation_id' => self::OPERATION_ID,
                'correlation_id' => self::CORRELATION_ID,
            ],
        ];
        $client = $this->createClient(
            503,
            json_encode($response, JSON_THROW_ON_ERROR)
        );

        $exception = $this->captureExecutionException(
            fn () => $client->execute(
                $this->operationRequest(),
                'rag_collection',
                self::OUTBOX_EVENT_ID
            )
        );

        $this->assertSame('execution_error', $exception->outcome);
        $this->assertSame(
            'AUTHENTICATION_UNAVAILABLE',
            $exception->errorCode
        );
    }

    public function testRejectsOverflowingOperationLengthBeforeIssuingCredentials(): void
    {
        $credentialIssuer = $this->createMock(
            DelegatedInternalTokenService::class
        );
        $credentialIssuer
            ->expects($this->never())
            ->method('issueCredentialBundle');
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->never())->method('request');
        $client = new KnowledgeIndexingExecutionClient(
            $credentialIssuer,
            $httpClient,
            'https://rag.internal',
            3,
            240
        );
        $request = $this->operationRequest();
        $request['expected_byte_length'] = '999999999999999999999999';

        try {
            $client->execute(
                $request,
                'rag_collection',
                self::OUTBOX_EVENT_ID
            );
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Indexing operation integer fields are invalid.',
                $exception->getMessage()
            );

            return;
        }

        $this->fail('Expected the invalid P6A request to be rejected.');
    }

    public function testRejectsRequestTimeoutThatCannotCoverExecutionBudget(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'RAG AI service timeouts are invalid.'
        );

        new KnowledgeIndexingExecutionClient(
            $this->createStub(DelegatedInternalTokenService::class),
            $this->createStub(CURLRequest::class),
            'https://rag.internal',
            3,
            200
        );
    }

    public function testRejectsRequestTimeoutThatExceedsP2LeaseBudget(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'RAG AI service timeouts are invalid.'
        );

        new KnowledgeIndexingExecutionClient(
            $this->createStub(DelegatedInternalTokenService::class),
            $this->createStub(CURLRequest::class),
            'https://rag.internal',
            3,
            271
        );
    }

    private function createClient(
        ?int $statusCode,
        ?string $responseBody,
        ?RuntimeException $requestException = null
    ): KnowledgeIndexingExecutionClient {
        $credentials = $this->credentialBundle();
        $credentialIssuer = $this->createMock(
            DelegatedInternalTokenService::class
        );
        $credentialIssuer
            ->expects($this->once())
            ->method('issueCredentialBundle')
            ->with(
                $this->callback(function (array $context): bool {
                    $this->assertSame(
                        'rag_collection',
                        $context['collection_name']
                    );
                    $this->assertSame('17', $context['document_id']);
                    $this->assertSame('28', $context['document_version_id']);
                    $this->assertArrayNotHasKey(
                        'job_id',
                        $context
                    );
                    $this->assertArrayNotHasKey(
                        'generation_database_id',
                        $context
                    );

                    return true;
                }),
                self::OPERATION_ID,
                self::CORRELATION_ID,
                self::OUTBOX_EVENT_ID
            )
            ->willReturn($credentials);

        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient
            ->expects($this->once())
            ->method('removeHeader')
            ->with('Authorization');
        $httpClient
            ->expects($this->once())
            ->method('setBody')
            ->with('');
        $requestExpectation = $httpClient
            ->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'https://rag.internal/prefix'
                    . '/internal/v1/knowledge/indexing/execute',
                $this->callback(function (array $options) use (
                    $credentials
                ): bool {
                    $this->assertSame(
                        'Bearer ' . $credentials['tokens']['index_execute'],
                        $options['headers']['Authorization']
                    );
                    $this->assertSame(self::CORRELATION_ID, $options[
                        'headers'
                    ]['X-Correlation-ID']);
                    $this->assertSame(
                        'application/json',
                        $options['headers']['Content-Type']
                    );
                    $this->assertSame(
                        (string) strlen($options['body']),
                        $options['headers']['Content-Length']
                    );
                    $this->assertSame(3.0, $options['connect_timeout']);
                    $this->assertSame(240.0, $options['timeout']);
                    $this->assertTrue($options['verify']);
                    $this->assertFalse($options['allow_redirects']);
                    $this->assertFalse($options['http_errors']);

                    $body = json_decode(
                        $options['body'],
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );
                    $this->assertSame($credentials, $body['credentials']);
                    $this->assertSame(
                        self::OPERATION_ID,
                        $body['request']['operation_id']
                    );
                    $this->assertSame(
                        self::CORRELATION_ID,
                        $body['request']['correlation_id']
                    );
                    $this->assertSame(
                        '17',
                        $body['request']['document_id']
                    );
                    $this->assertSame(
                        '28',
                        $body['request']['document_version_id']
                    );
                    $this->assertArrayNotHasKey(
                        'job_id',
                        $body['request']
                    );
                    $this->assertArrayNotHasKey(
                        'generation_database_id',
                        $body['request']
                    );

                    return true;
                })
            );

        if ($requestException !== null) {
            $requestExpectation->willThrowException($requestException);
        } else {
            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn($statusCode);
            $response->method('getBody')->willReturn($responseBody);
            $requestExpectation->willReturn($response);
        }

        return new KnowledgeIndexingExecutionClient(
            $credentialIssuer,
            $httpClient,
            'https://rag.internal/prefix/',
            3,
            240
        );
    }

    private function operationRequest(): array
    {
        return [
            'contract_version' => '5f-p6a-v1',
            'operation_id' => self::OPERATION_ID,
            'correlation_id' => self::CORRELATION_ID,
            'organization_id' => 'mediassist',
            'generation_id' => '66666666-6666-4666-8666-666666666666',
            'generation_database_id' => '9',
            'document_id' => 17,
            'document_version_id' => 28,
            'job_id' => 41,
            'expected_content_hash' => str_repeat('a', 64),
            'expected_byte_length' => 4096,
            'expected_chunk_count' => 3,
            'embedding_model' => 'gemini-embedding-001',
            'embedding_config_fingerprint' => str_repeat('b', 64),
            'chunker_config_fingerprint' => str_repeat('c', 64),
            'vector_config_fingerprint' => str_repeat('d', 64),
        ];
    }

    private function credentialBundle(): array
    {
        return [
            'contract_version' => '5f-p6e-pre-b-v1',
            'operation_id' => self::OPERATION_ID,
            'correlation_id' => self::CORRELATION_ID,
            'claim_context' => [
                'outbox_event_id' => self::OUTBOX_EVENT_ID,
                'claim_owner' => 'synthetic-worker',
                'fencing_token' => 9,
                'claim_attempt' => 2,
            ],
            'execution_attempt_uuid' => self::EXECUTION_ATTEMPT_UUID,
            'tokens' => [
                'index_execute' => self::EXECUTE_TOKEN,
                'generation_verify' => 'synthetic-generation-token',
                'file_read' => 'synthetic-file-token',
                'indexing_result' => 'synthetic-result-token',
                'execution_lifecycle' => 'synthetic-lifecycle-token',
            ],
        ];
    }

    private function successResponse(
        string $outcome,
        string $resultStatus
    ): array {
        return [
            'success' => true,
            'data' => [
                'contract_version' => '5f-p6e-a-v1',
                'outcome' => $outcome,
                'operation_id' => self::OPERATION_ID,
                'correlation_id' => self::CORRELATION_ID,
                'result_status' => $resultStatus,
            ],
        ];
    }

    private function captureExecutionException(
        callable $callback
    ): KnowledgeIndexingExecutionException {
        try {
            $callback();
        } catch (KnowledgeIndexingExecutionException $exception) {
            return $exception;
        }

        $this->fail('Expected the execution client to reject the response.');
    }
}
