<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentProviderException;
use App\Services\Agent\AgentProviderFactory;
use App\Services\Agent\AgentProviderResponseValidator;
use App\Services\Agent\AgentSecurityLogger;
use App\Services\Agent\GeminiProvider;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\GeminiProvider as GeminiProviderConfig;
use Psr\Log\LoggerInterface;

final class GeminiProviderTest extends CIUnitTestCase
{
    public function testFactoryReturnsGeminiProvider(): void
    {
        $factory = new AgentProviderFactory(
            $this->config(),
            $this->createStub(CURLRequest::class),
            $this->securityLogger()
        );

        $this->assertInstanceOf(GeminiProvider::class, $factory->create());
    }

    public function testMissingApiKeyFailsBeforeProviderRequest(): void
    {
        $config = $this->config();
        $config->apiKey = '';
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->never())->method('request');

        $exception = $this->providerException(
            fn () => $this->provider($httpClient, $config)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_CONFIGURATION,
            $exception->category()
        );
        $this->assertStringNotContainsString('secret', $exception->getMessage());
    }

    public function testMissingModelFailsBeforeProviderRequest(): void
    {
        $config = $this->config();
        $config->model = '';
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->never())->method('request');

        $exception = $this->providerException(
            fn () => $this->provider($httpClient, $config)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_CONFIGURATION,
            $exception->category()
        );
    }

    public function testRetryConfigurationCannotExceedOne(): void
    {
        $config = $this->config();
        $config->maxRetries = 2;
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->never())->method('request');

        $exception = $this->providerException(
            fn () => $this->provider($httpClient, $config)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_CONFIGURATION,
            $exception->category()
        );
    }

    public function testUsesGeminiEndpointHeaderAndStructuredTextRequest(): void
    {
        $apiKey = 'test-secret-gemini-api-key';
        $config = $this->config();
        $config->apiKey = $apiKey;
        $httpClient = $this->endpointCheckingClient(
            $apiKey,
            $this->providerResponse('Hello from Gemini.')
        );

        $result = $this->provider($httpClient, $config)->complete([
            'system_instruction' => 'server instruction',
            'messages' => [
                ['role' => 'assistant', 'content' => 'Earlier response.'],
                ['role' => 'user', 'content' => 'Hello.'],
            ],
        ]);

        $this->assertStringStartsWith('Hello from Gemini.', $result['message']);
        $this->assertSame([], $result['tool_calls']);
    }

    public function testNormalizesProviderResponseAndUsage(): void
    {
        $httpClient = $this->client([
            $this->providerResponse(
                'A safe response.',
                ['promptTokenCount' => 17, 'candidatesTokenCount' => 9]
            ),
        ]);

        $result = $this->provider($httpClient)->complete($this->request());

        $this->assertStringStartsWith('A safe response.', $result['message']);
        $this->assertSame([], $result['tool_calls']);
        $this->assertSame(
            ['prompt_tokens' => 17, 'completion_tokens' => 9],
            $result['usage']
        );
        $this->assertSame('stop', $result['finish_reason']);
    }

    public function testMissingUsageIsRepresentedAsUnknown(): void
    {
        $httpClient = $this->client([
            $this->providerResponse('A safe response.', null),
        ]);

        $result = $this->provider($httpClient)->complete($this->request());

        $this->assertSame(
            ['prompt_tokens' => null, 'completion_tokens' => null],
            $result['usage']
        );
    }

    public function testProviderCannotEchoConfiguredApiKey(): void
    {
        $apiKey = 'test-secret-gemini-api-key';
        $config = $this->config();
        $config->apiKey = $apiKey;
        $httpClient = $this->client([
            $this->providerResponse('The configured value is ' . $apiKey),
        ]);

        $result = $this->provider($httpClient, $config)
            ->complete($this->request());

        $this->assertStringNotContainsString($apiKey, $result['message']);
    }

    public function testInvalidUsageMetadataIsRejected(): void
    {
        $httpClient = $this->client([
            $this->providerResponse(
                'A safe response.',
                ['promptTokenCount' => null, 'candidatesTokenCount' => 3]
            ),
        ]);

        $exception = $this->providerException(
            fn () => $this->provider($httpClient)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_PROVIDER_RESPONSE,
            $exception->category()
        );
    }

    public function testMalformedStructuredJsonIsRejected(): void
    {
        $httpClient = $this->client([
            $this->rawProviderResponse('{"message":'),
        ]);

        $exception = $this->providerException(
            fn () => $this->provider($httpClient)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_PROVIDER_RESPONSE,
            $exception->category()
        );
    }

    public function testEmptyAndTruncatedProviderResponsesAreRejected(): void
    {
        foreach ([
            $this->rawProviderResponse(''),
            $this->providerResponse(
                '{"message":"unfinished"}',
                finishReason: 'MAX_TOKENS'
            ),
        ] as $response) {
            $httpClient = $this->client([$response]);

            $exception = $this->providerException(
                fn () => $this->provider($httpClient)
                    ->complete($this->request())
            );

            $this->assertSame(
                AgentProviderException::INVALID_PROVIDER_RESPONSE,
                $exception->category()
            );
        }
    }

    public function testLocalValidatorRejectsUnknownFieldsAndMalformedToolCalls(): void
    {
        $validator = new AgentProviderResponseValidator();
        $validResponse = [
            'message' => null,
            'tool_calls' => [
                [
                    'id' => 'provider-call-1',
                    'name' => 'list_available_slots',
                    'arguments' => [],
                ],
            ],
            'usage' => [
                'prompt_tokens' => null,
                'completion_tokens' => 2,
            ],
            'finish_reason' => 'tool_calls',
        ];

        $this->assertSame($validResponse, $validator->validate($validResponse));

        foreach ([
            [...$validResponse, 'unexpected' => 'field'],
            [
                ...$validResponse,
                'tool_calls' => [
                    [
                        'id' => 'provider-call-1',
                        'name' => 'not allowed!',
                        'arguments' => [],
                    ],
                ],
            ],
            [
                ...$validResponse,
                'usage' => ['prompt_tokens' => -1, 'completion_tokens' => 2],
            ],
        ] as $invalidResponse) {
            try {
                $validator->validate($invalidResponse);
                $this->fail('Expected the invalid response to be rejected.');
            } catch (AgentProviderException $exception) {
                $this->assertSame(
                    AgentProviderException::LOCAL_VALIDATION_FAILURE,
                    $exception->category()
                );
            }
        }
    }

    public function testRateLimitRetriesAtMostOnce(): void
    {
        $httpClient = $this->client([
            $this->providerResponse('', status: 429),
            $this->providerResponse('', status: 429),
        ]);

        $exception = $this->providerException(
            fn () => $this->provider(
                $httpClient,
                sleeper: static function (int $microseconds): void {
                }
            )->complete($this->request())
        );

        $this->assertSame(AgentProviderException::RATE_LIMIT, $exception->category());
    }

    public function testServerErrorRetriesOnceThenReturnsValidResponse(): void
    {
        $httpClient = $this->client([
            $this->providerResponse('', status: 503),
            $this->providerResponse('Recovered response.'),
        ]);

        $result = $this->provider(
            $httpClient,
            sleeper: static function (int $microseconds): void {
            }
        )->complete($this->request());

        $this->assertStringStartsWith('Recovered response.', $result['message']);
    }

    public function testTimeoutIsClassifiedAndDoesNotLeakTransportDetails(): void
    {
        $config = $this->config();
        $config->maxRetries = 0;
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->once())
            ->method('removeHeader')
            ->with('x-goog-api-key')
            ->willReturnSelf();
        $httpClient->expects($this->once())
            ->method('setBody')
            ->with('')
            ->willReturnSelf();
        $httpClient->expects($this->once())
            ->method('request')
            ->willThrowException(new HTTPException(
                'raw provider details and secret',
                CURLE_OPERATION_TIMEDOUT
            ));

        $exception = $this->providerException(
            fn () => $this->provider($httpClient, $config)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::PROVIDER_TIMEOUT,
            $exception->category()
        );
        $this->assertStringNotContainsString('secret', $exception->getMessage());
        $this->assertStringNotContainsString(
            'raw provider details',
            $exception->getMessage()
        );
    }

    public function testUnexpectedTransportFailureIsSafeAndNotRetried(): void
    {
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->once())
            ->method('removeHeader')
            ->with('x-goog-api-key')
            ->willReturnSelf();
        $httpClient->expects($this->once())
            ->method('setBody')
            ->with('')
            ->willReturnSelf();
        $httpClient->expects($this->once())
            ->method('request')
            ->willThrowException(new \RuntimeException(
                'raw transport details and secret'
            ));

        $exception = $this->providerException(
            fn () => $this->provider($httpClient)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::TRANSPORT_FAILURE,
            $exception->category()
        );
        $this->assertStringNotContainsString('secret', $exception->getMessage());
        $this->assertStringNotContainsString(
            'raw transport details',
            $exception->getMessage()
        );
    }

    public function testPermanentClientErrorIsNotRetried(): void
    {
        $httpClient = $this->client([$this->providerResponse('', status: 400)]);

        $exception = $this->providerException(
            fn () => $this->provider($httpClient)->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_REQUEST,
            $exception->category()
        );
    }

    public function testApiKeyIsNotIncludedInFailureLogsOrExceptions(): void
    {
        $apiKey = 'test-secret-gemini-api-key';
        $config = $this->config();
        $config->apiKey = $apiKey;
        $psrLogger = $this->createMock(LoggerInterface::class);
        $psrLogger->expects($this->once())
            ->method('log')
            ->with(
                'warning',
                'agent.provider.failed',
                $this->callback(static function (array $context): bool {
                    return $context['error_category']
                            === AgentProviderException::AUTHENTICATION_FAILURE
                        && $context['http_status'] === 401
                        && ! array_key_exists('message', $context)
                        && ! array_key_exists('api_key', $context);
                })
            );
        $httpClient = $this->client([
            $this->providerResponse('', status: 401),
        ]);

        $exception = $this->providerException(
            fn () => $this->provider(
                $httpClient,
                $config,
                new AgentSecurityLogger($psrLogger)
            )->complete($this->request())
        );

        $this->assertStringNotContainsString($apiKey, $exception->getMessage());
    }

    public function testBrowserModelOverrideIsRejectedBeforeRequest(): void
    {
        $httpClient = $this->createMock(CURLRequest::class);
        $httpClient->expects($this->never())->method('request');

        $exception = $this->providerException(
            fn () => $this->provider($httpClient)->complete([
                ...$this->request(),
                'model' => 'browser-selected-model',
            ])
        );

        $this->assertSame(
            AgentProviderException::INVALID_REQUEST,
            $exception->category()
        );
    }

    public function testGeminiFunctionCallOutputIsRejectedWithoutExecution(): void
    {
        $providerResponse = json_encode([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [[
                        'functionCall' => [
                            'name' => 'list_available_slots',
                            'args' => [],
                        ],
                    ]],
                ],
            ]],
        ], JSON_THROW_ON_ERROR);
        $httpClient = $this->client([
            $this->rawProviderResponse($providerResponse),
        ]);

        $exception = $this->providerException(
            fn () => $this->provider($httpClient)
                ->complete($this->request())
        );

        $this->assertSame(
            AgentProviderException::INVALID_PROVIDER_RESPONSE,
            $exception->category()
        );
    }

    private function provider(
        CURLRequest $httpClient,
        ?GeminiProviderConfig $config = null,
        ?AgentSecurityLogger $logger = null,
        ?callable $sleeper = null
    ): GeminiProvider {
        return new GeminiProvider(
            $config ?? $this->config(),
            $httpClient,
            $logger ?? $this->securityLogger(),
            null,
            null,
            $sleeper
        );
    }

    private function config(): GeminiProviderConfig
    {
        $config = new GeminiProviderConfig();
        $config->apiKey = 'test-secret-gemini-api-key';
        $config->model = 'gemini-test-model';
        $config->apiBaseUrl = 'https://generativelanguage.googleapis.com';
        $config->apiVersion = 'v1beta';
        $config->timeoutSeconds = 12;
        $config->maxOutputTokens = 1024;
        $config->maxRetries = 1;

        return $config;
    }

    private function securityLogger(): AgentSecurityLogger
    {
        return new AgentSecurityLogger($this->createStub(LoggerInterface::class));
    }

    private function providerException(callable $operation): AgentProviderException
    {
        try {
            $operation();
        } catch (AgentProviderException $exception) {
            return $exception;
        }

        $this->fail('Expected the provider request to fail safely.');
    }

    private function client(
        array $responses,
        ?string $expectedUrl = null,
        ?callable $requestValidator = null,
        ?int $expectedCalls = null
    ): CURLRequest {
        $expectedCalls ??= count($responses);
        $client = $this->createMock(CURLRequest::class);
        $client->expects($this->exactly($expectedCalls))
            ->method('removeHeader')
            ->with('x-goog-api-key')
            ->willReturnSelf();
        $client->expects($this->exactly($expectedCalls))
            ->method('setBody')
            ->with('')
            ->willReturnSelf();

        if ($expectedCalls > 0) {
            $requestExpectation = $client->expects(
                $this->exactly($expectedCalls)
            )->method('request');
            $requestExpectation->with(
                'POST',
                $expectedUrl ?? $this->anything(),
                $this->callback(
                    $requestValidator ?? static fn (array $options): bool => true
                )
            );
            if ($responses !== []) {
                $requestExpectation->willReturnOnConsecutiveCalls(...$responses);
            }
        }

        return $client;
    }

    private function endpointCheckingClient(
        string $apiKey,
        ResponseInterface $response
    ): CURLRequest {
        return $this->client(
            [$response],
            'https://generativelanguage.googleapis.com/v1beta'
                . '/models/gemini-test-model:generateContent',
            function (array $options) use ($apiKey): bool {
                $this->assertSame(
                    $apiKey,
                    $options['headers']['x-goog-api-key']
                );
                $this->assertArrayNotHasKey(
                    'Authorization',
                    $options['headers']
                );
                $this->assertSame(true, $options['verify']);
                $this->assertSame(false, $options['allow_redirects']);
                $this->assertSame(false, $options['http_errors']);
                $this->assertGreaterThan(0, $options['timeout']);

                $body = json_decode(
                    $options['body'],
                    true,
                    32,
                    JSON_THROW_ON_ERROR
                );
                $this->assertSame(
                    'server instruction',
                    $body['systemInstruction']['parts'][0]['text']
                );
                $this->assertSame('model', $body['contents'][0]['role']);
                $this->assertSame('user', $body['contents'][1]['role']);
                $this->assertSame(
                    'application/json',
                    $body['generationConfig']['responseMimeType']
                );
                $this->assertSame(
                    'object',
                    $body['generationConfig']['responseJsonSchema']['type']
                );
                $this->assertSame(
                    ['message'],
                    $body['generationConfig']['responseJsonSchema']['required']
                );
                $this->assertArrayNotHasKey('tools', $body);
                $this->assertStringNotContainsString($apiKey, $options['body']);

                return true;
            }
        );
    }

    private function providerResponse(
        string $message,
        ?array $usage = ['promptTokenCount' => 4, 'candidatesTokenCount' => 3],
        string $finishReason = 'STOP',
        int $status = 200
    ): ResponseInterface {
        $structured = $message === ''
            ? ''
            : json_encode(['message' => $message], JSON_THROW_ON_ERROR);

        return $this->rawProviderResponse(
            json_encode([
                'candidates' => [[
                    'finishReason' => $finishReason,
                    'content' => ['parts' => [['text' => $structured]]],
                ]],
                ...($usage === null ? [] : ['usageMetadata' => $usage]),
            ], JSON_THROW_ON_ERROR),
            $finishReason,
            $status
        );
    }

    private function rawProviderResponse(
        string $body,
        string $finishReason = 'STOP',
        int $status = 200
    ): ResponseInterface {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);

        return $response;
    }

    private function request(): array
    {
        return [
            'messages' => [['role' => 'user', 'content' => 'Hello.']],
        ];
    }
}
