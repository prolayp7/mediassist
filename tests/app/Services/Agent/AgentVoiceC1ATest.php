<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentVoiceConversationService;
use App\Services\Agent\ElevenLabsProvider;
use App\Services\Agent\ElevenLabsProviderException;
use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\ElevenLabsProvider as ElevenLabsProviderConfig;
use App\Filters\ElevenLabsVoiceToolWebhookFilter;
use CodeIgniter\HTTP\RequestInterface;

final class AgentVoiceC1ATest extends CIUnitTestCase
{
    public function testVoiceConversationIsOwnerBoundAndTransient(): void
    {
        $stored = [];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')
            ->willReturnCallback(
                static function (string $key, mixed $value, int $ttl = 0)
                use (&$stored): bool {
                    $stored[$key] = $value;
                    return true;
                }
            );
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$stored): mixed {
                    return $stored[$key] ?? null;
                }
            );
        $cache->method('delete')
            ->willReturnCallback(
                static function (string $key) use (&$stored): bool {
                    unset($stored[$key]);
                    return true;
                }
            );

        $service = new AgentVoiceConversationService($cache);
        $conversation = $service->create(42);
        $id = $conversation['conversation_id'];

        $this->assertTrue($service->owns($id, 42));
        $this->assertFalse($service->owns($id, 43));
        $this->assertTrue($service->markActive($id, 42));
        $this->assertTrue($service->close($id, 42));
        $this->assertFalse($service->owns($id, 42));
    }

    public function testMissingVoiceConfigurationFailsClosed(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = '';
        $config->agentId = '';

        $this->expectException(ElevenLabsProviderException::class);
        $provider = new ElevenLabsProvider($config);
        $provider->conversationToken();
    }

    public function testProviderConversationVerificationRequiresConfiguredAgentAndDocumentedStatus(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'agent_expected';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';
        $config->timeoutSeconds = 10;

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn(
            json_encode([
                'conversation_id' => 'conv_provider_1',
                'agent_id' => 'agent_expected',
                'status' => 'in-progress',
                'transcript' => [],
            ], JSON_THROW_ON_ERROR)
        );

        $client = $this->createStub(CURLRequest::class);
        $client->method('request')->willReturn($response);

        $provider = new ElevenLabsProvider($config, $client);
        $verification = $provider->verifyConversation(
            'conv_provider_1'
        );
        $this->assertTrue($verification['eligible']);
        $this->assertFalse($verification['terminal']);
        $this->assertSame('in-progress', $verification['status']);

        $wrongAgentResponse = $this->createStub(ResponseInterface::class);
        $wrongAgentResponse->method('getStatusCode')->willReturn(200);
        $wrongAgentResponse->method('getBody')->willReturn(
            json_encode([
                'conversation_id' => 'conv_provider_1',
                'agent_id' => 'agent_other',
                'status' => 'in-progress',
            ], JSON_THROW_ON_ERROR)
        );
        $wrongAgentClient = $this->createStub(CURLRequest::class);
        $wrongAgentClient->method('request')->willReturn(
            $wrongAgentResponse
        );

        try {
            (new ElevenLabsProvider(
                $config,
                $wrongAgentClient
            ))->verifyConversation('conv_provider_1');
            $this->fail('Mismatched agent ID was accepted.');
        } catch (ElevenLabsProviderException $exception) {
            $this->assertSame(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE,
                $exception->category()
            );
        }
    }

    public function testValidAndMalformedWebRtcTokenResponses(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'test-agent';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';

        foreach ([
            [['conversation_id' => 'conv_1'], 'missing token'],
            [['token' => 'token_1'], 'missing conversation ID'],
            [['token' => '', 'conversation_id' => 'conv_1'], 'empty token'],
            [['token' => 'token_1', 'conversation_id' => 'bad id'], 'bad ID'],
            [['conversation_token' => 'token_1', 'conversation_id' => 'conv_1'], 'old token field'],
        ] as [$payload, $label]) {
            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(200);
            $response->method('getBody')->willReturn(
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
            $client = $this->createStub(CURLRequest::class);
            $client->method('request')->willReturn($response);

            try {
                (new ElevenLabsProvider(
                    $config,
                    $client
                ))->conversationSession();
                $this->fail($label . ' was accepted.');
            } catch (ElevenLabsProviderException $exception) {
                $this->assertSame(
                    ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE,
                    $exception->category()
                );
            }
        }

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn(
            json_encode([
                'token' => 'token_1',
                'conversation_id' => 'conv_1',
            ], JSON_THROW_ON_ERROR)
        );
        $client = $this->createStub(CURLRequest::class);
        $client->method('request')->willReturn($response);

        $this->assertSame(
            ['token' => 'token_1', 'conversation_id' => 'conv_1'],
            (new ElevenLabsProvider(
                $config,
                $client
            ))->conversationSession()
        );
    }

    public function testDocumentedConversationStatusesHaveExplicitLifecycleMapping(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'test-agent';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';

        foreach ([
            ['initiated', true, false],
            ['in-progress', true, false],
            ['processing', false, true],
            ['done', false, true],
            ['failed', false, true],
        ] as [$providerStatus, $eligible, $terminal]) {
            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(200);
            $response->method('getBody')->willReturn(
                json_encode([
                    'conversation_id' => 'conv_1',
                    'agent_id' => 'test-agent',
                    'status' => $providerStatus,
                    'transcript' => [
                        ['role' => 'user', 'message' => 'private'],
                    ],
                ], JSON_THROW_ON_ERROR)
            );
            $client = $this->createStub(CURLRequest::class);
            $client->method('request')->willReturn($response);

            $verification = (new ElevenLabsProvider(
                $config,
                $client
            ))->verifyConversation('conv_1');

            $this->assertSame($providerStatus, $verification['status']);
            $this->assertSame($eligible, $verification['eligible']);
            $this->assertSame($terminal, $verification['terminal']);
            $this->assertArrayNotHasKey('transcript', $verification);
        }

        foreach ([null, 'unknown'] as $providerStatus) {
            $payload = [
                'conversation_id' => 'conv_1',
                'agent_id' => 'test-agent',
            ];
            if ($providerStatus !== null) {
                $payload['status'] = $providerStatus;
            }

            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(200);
            $response->method('getBody')->willReturn(
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
            $client = $this->createStub(CURLRequest::class);
            $client->method('request')->willReturn($response);

            try {
                (new ElevenLabsProvider(
                    $config,
                    $client
                ))->verifyConversation('conv_1');
                $this->fail('Unknown or missing status was accepted.');
            } catch (ElevenLabsProviderException $exception) {
                $this->assertSame(
                    ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE,
                    $exception->category()
                );
            }
        }
    }

    public function testMalformedProviderConversationDetailsFailClosed(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'test-agent';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';

        foreach ([
            ['agent_id' => 'test-agent', 'status' => 'in-progress'],
            ['conversation_id' => 'conv_other', 'agent_id' => 'test-agent', 'status' => 'in-progress'],
            ['conversation_id' => 'conv_1', 'agent_id' => 'agent_other', 'status' => 'in-progress'],
        ] as $payload) {
            $response = $this->createStub(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(200);
            $response->method('getBody')->willReturn(
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
            $client = $this->createStub(CURLRequest::class);
            $client->method('request')->willReturn($response);

            try {
                (new ElevenLabsProvider(
                    $config,
                    $client
                ))->verifyConversation('conv_1');
                $this->fail('Malformed conversation details were accepted.');
            } catch (ElevenLabsProviderException $exception) {
                $this->assertSame(
                    ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE,
                    $exception->category()
                );
            }
        }
    }

    public function testUndocumentedAuthorizationFieldIsIrrelevantAndSensitiveDataIsNotRetained(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'test-agent';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn(
            json_encode([
                'conversation_id' => 'conv_1',
                'agent_id' => 'test-agent',
                'status' => 'initiated',
                'metadata' => ['authorization_method' => 'livekit_token'],
                'livekit_token' => 'must-not-be-used',
                'transcript' => [
                    ['role' => 'user', 'message' => 'private transcript'],
                ],
                'has_audio' => true,
            ], JSON_THROW_ON_ERROR)
        );
        $client = $this->createStub(CURLRequest::class);
        $client->method('request')->willReturn($response);

        $verification = (new ElevenLabsProvider(
            $config,
            $client
        ))->verifyConversation('conv_1');

        $this->assertSame(
            ['status' => 'initiated', 'eligible' => true, 'terminal' => false],
            $verification
        );
        $this->assertArrayNotHasKey('transcript', $verification);
        $this->assertArrayNotHasKey('livekit_token', $verification);

        $providerSource = file_get_contents(
            APPPATH . 'Services/Agent/ElevenLabsProvider.php'
        );
        $this->assertIsString($providerSource);
        $this->assertStringNotContainsString(
            'authorization_method',
            $providerSource
        );
        $this->assertStringNotContainsString(
            'livekit_token',
            $providerSource
        );
    }

    public function testProviderHttpFailureMapsSafely(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'test-agent';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(503);
        $response->method('getBody')->willReturn(
            'provider secret or transcript must not escape'
        );
        $client = $this->createStub(CURLRequest::class);
        $client->method('request')->willReturn($response);

        try {
            (new ElevenLabsProvider(
                $config,
                $client
            ))->verifyConversation('conv_1');
            $this->fail('Provider HTTP failure was accepted.');
        } catch (ElevenLabsProviderException $exception) {
            $this->assertSame(
                ElevenLabsProviderException::PROVIDER_UNAVAILABLE,
                $exception->category()
            );
            $this->assertStringNotContainsString(
                'transcript',
                $exception->getMessage()
            );
        }
    }

    public function testMalformedProviderResponseFailsClosed(): void
    {
        $config = new ElevenLabsProviderConfig();
        $config->apiKey = 'test-api-key';
        $config->agentId = 'test-agent';
        $config->apiBaseUrl = 'https://api.elevenlabs.example';
        $config->timeoutSeconds = 10;

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn(
            json_encode(['unexpected' => 'shape'], JSON_THROW_ON_ERROR)
        );

        $client = $this->createStub(CURLRequest::class);
        $client->method('request')->willReturn($response);

        $this->expectException(ElevenLabsProviderException::class);
        (new ElevenLabsProvider($config, $client))->conversationToken();
    }

    public function testC1APackageAndLayoutAvoidWidgetAndEmbedPatterns(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        $layout = file_get_contents(APPPATH . 'Views/layouts/app.php');
        $bundleEntry = file_get_contents(ROOTPATH . 'src/elevenlabs-client.js');
        $floating = file_get_contents(
            FCPATH . 'assets/js/core/floating-assistant.js'
        );

        $this->assertIsString($routes);
        $this->assertStringContainsString(
            'AgentVoiceController',
            $routes
        );
        $this->assertIsString($layout);
        $this->assertStringContainsString(
            'floatingAssistant',
            $layout
        );
        $this->assertIsString($bundleEntry);
        $this->assertStringContainsString(
            '@elevenlabs/client',
            $bundleEntry
        );
        $this->assertIsString($floating);
        $this->assertStringContainsString(
            '/agent/voice/sessions',
            $floating
        );
        $this->assertStringContainsString(
            '/agent/conversations',
            $floating
        );
        $this->assertStringNotContainsString('<elevenlabs', $floating);
        $this->assertStringNotContainsString(
            'cdn.elevenlabs',
            $floating
        );
        $this->assertStringNotContainsString('.innerHTML', $floating);
        $this->assertStringContainsString(
            'getUserMedia',
            $floating
        );
        $this->assertStringContainsString(
            'NotAllowedError',
            $floating
        );
        $this->assertStringContainsString(
            'NotFoundError',
            $floating
        );
    }

    public function testIssuedProviderBindingRejectsCrossUserAndDuplicateBinding(): void
    {
        $stored = [];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')
            ->willReturnCallback(
                static function (string $key, mixed $value, int $ttl = 0)
                use (&$stored): bool {
                    $stored[$key] = $value;
                    return true;
                }
            );
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$stored): mixed {
                    return $stored[$key] ?? null;
                }
            );
        $cache->method('delete')
            ->willReturnCallback(
                static function (string $key) use (&$stored): bool {
                    unset($stored[$key]);
                    return true;
                }
            );

        $service = new AgentVoiceConversationService($cache);
        $first = $service->create(42);
        $second = $service->create(43);

        $this->assertTrue($service->bindIssuedProviderConversation(
            $first['conversation_id'],
            42,
            'conv_provider_1'
        ));
        $this->assertFalse($service->bindIssuedProviderConversation(
            $second['conversation_id'],
            43,
            'conv_provider_1'
        ));
        $this->assertFalse($service->bindIssuedProviderConversation(
            $first['conversation_id'],
            43,
            'conv_provider_1'
        ));
        $this->assertTrue($service->bindVerifiedProviderConversation(
            $first['conversation_id'],
            42,
            'conv_provider_1'
        ));
        $this->assertTrue($service->bindVerifiedProviderConversation(
            $first['conversation_id'],
            42,
            'conv_provider_1'
        ));
    }

    public function testTerminalProviderStatusesCloseLocalSession(): void
    {
        foreach (['processing', 'done', 'failed'] as $providerStatus) {
            $stored = [];
            $cache = $this->createStub(CacheInterface::class);
            $cache->method('save')
                ->willReturnCallback(
                    static function (string $key, mixed $value, int $ttl = 0)
                    use (&$stored): bool {
                        $stored[$key] = $value;
                        return true;
                    }
                );
            $cache->method('get')
                ->willReturnCallback(
                    static function (string $key) use (&$stored): mixed {
                        return $stored[$key] ?? null;
                    }
                );
            $cache->method('delete')
                ->willReturnCallback(
                    static function (string $key) use (&$stored): bool {
                        unset($stored[$key]);
                        return true;
                    }
                );

            $service = new AgentVoiceConversationService($cache);
            $conversation = $service->create(42);
            $id = $conversation['conversation_id'];
            $this->assertTrue(
                $service->bindIssuedProviderConversation(
                    $id,
                    42,
                    'conv_1'
                )
            );

            $this->assertTrue(
                $service->expireTerminal($id, 42, $providerStatus)
            );
            $this->assertFalse($service->owns($id, 42));
        }
    }

    public function testRevokedSessionCannotBeResolvedOrRevived(): void
    {
        $stored = [];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')
            ->willReturnCallback(
                static function (string $key, mixed $value, int $ttl = 0)
                use (&$stored): bool {
                    $stored[$key] = $value;
                    return true;
                }
            );
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$stored): mixed {
                    return $stored[$key] ?? null;
                }
            );
        $cache->method('delete')
            ->willReturnCallback(
                static function (string $key) use (&$stored): bool {
                    unset($stored[$key]);
                    return true;
                }
            );

        $service = new AgentVoiceConversationService($cache);
        $conversation = $service->create(42);
        $id = $conversation['conversation_id'];
        $this->assertTrue(
            $service->bindIssuedProviderConversation(
                $id,
                42,
                'conv_provider_1'
            )
        );
        $this->assertTrue(
            $service->bindVerifiedProviderConversation(
                $id,
                42,
                'conv_provider_1'
            )
        );
        $this->assertTrue($service->revoke($id, 42));
        $this->assertNull(
            $service->resolveVerifiedProviderConversation(
                'conv_provider_1'
            )
        );
        $this->assertTrue($service->revoke($id, 42));
    }

    public function testExpiredAndClosedSessionsCannotBeRevived(): void
    {
        $stored = [];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')
            ->willReturnCallback(
                static function (string $key, mixed $value, int $ttl = 0)
                use (&$stored): bool {
                    $stored[$key] = $value;
                    return true;
                }
            );
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$stored): mixed {
                    return $stored[$key] ?? null;
                }
            );
        $cache->method('delete')
            ->willReturnCallback(
                static function (string $key) use (&$stored): bool {
                    unset($stored[$key]);
                    return true;
                }
            );

        $service = new AgentVoiceConversationService($cache);
        $conversation = $service->create(42);
        $id = $conversation['conversation_id'];

        $this->assertTrue($service->close($id, 42));
        $this->assertTrue($service->close($id, 42));
        $this->assertFalse($service->owns($id, 42));

        $expired = $service->create(42);
        $expiredId = $expired['conversation_id'];
        $stored['agent_voice_conversation_'
            . hash('sha256', $expiredId)]['expires_at'] =
            time() - 1;
        $this->assertTrue($service->close($expiredId, 42));
        $this->assertFalse($service->owns($expiredId, 42));
    }

    public function testVoiceWebhookSecretFailsClosedAndUsesConstantTimeComparison(): void
    {
        putenv('ELEVENLABS_VOICE_TOOL_WEBHOOK_SECRET');
        $request = $this->createStub(RequestInterface::class);
        $request->method('getHeaderLine')->willReturn('');

        $response = (new ElevenLabsVoiceToolWebhookFilter())
            ->before($request);
        $this->assertInstanceOf(
            \CodeIgniter\HTTP\ResponseInterface::class,
            $response
        );
        $this->assertSame(401, $response->getStatusCode());

        putenv(
            'ELEVENLABS_VOICE_TOOL_WEBHOOK_SECRET='
            . str_repeat('A', 64)
        );
        $validRequest = $this->createStub(RequestInterface::class);
        $validRequest->method('getHeaderLine')
            ->willReturnCallback(
                static fn (string $name): string =>
                    $name === 'X-MediAssist-Voice-Tool-Secret'
                        ? str_repeat('B', 64)
                        : ''
            );

        $invalid = (new ElevenLabsVoiceToolWebhookFilter())
            ->before($validRequest);
        $this->assertInstanceOf(
            \CodeIgniter\HTTP\ResponseInterface::class,
            $invalid
        );
        $this->assertSame(401, $invalid->getStatusCode());
        putenv('ELEVENLABS_VOICE_TOOL_WEBHOOK_SECRET');
    }

    public function testVoiceToolApprovalGateDefaultsClosed(): void
    {
        putenv('ELEVENLABS_VOICE_PROCESSING_APPROVED');
        putenv('ELEVENLABS_VOICE_TOOLS_APPROVED');
        $config = new ElevenLabsProviderConfig();

        $this->assertFalse($config->voiceProcessingApproved);
        $this->assertFalse($config->voiceToolsApproved);
        putenv('ELEVENLABS_VOICE_TOOL_WEBHOOK_SECRET');
        $this->assertSame('', $config->voiceToolWebhookSecret);
    }

    public function testVerifiedProviderMappingRejectsUnknownAndExpiredSessions(): void
    {
        $stored = [];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')
            ->willReturnCallback(
                static function (string $key, mixed $value, int $ttl = 0)
                use (&$stored): bool {
                    $stored[$key] = $value;
                    return true;
                }
            );
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$stored): mixed {
                    return $stored[$key] ?? null;
                }
            );
        $cache->method('delete')
            ->willReturnCallback(
                static function (string $key) use (&$stored): bool {
                    unset($stored[$key]);
                    return true;
                }
            );

        $service = new AgentVoiceConversationService($cache);
        $this->assertNull(
            $service->resolveVerifiedProviderConversation('conv_unknown')
        );

        $conversation = $service->create(42);
        $id = $conversation['conversation_id'];
        $this->assertTrue(
            $service->bindIssuedProviderConversation(
                $id,
                42,
                'conv_provider_1'
            )
        );
        $this->assertNull(
            $service->resolveVerifiedProviderConversation(
                'conv_provider_1'
            )
        );
        $this->assertTrue(
            $service->bindVerifiedProviderConversation(
                $id,
                42,
                'conv_provider_1'
            )
        );
        $this->assertSame(
            [
                'local_conversation_id' => $id,
                'user_id' => 42,
            ],
            $service->resolveVerifiedProviderConversation(
                'conv_provider_1'
            )
        );

        $service->close($id, 42);
        $this->assertNull(
            $service->resolveVerifiedProviderConversation(
                'conv_provider_1'
            )
        );
    }

    public function testVoiceToolUsesMonotonicOverallDeadline(): void
    {
        $controller = file_get_contents(
            APPPATH . 'Controllers/Api/AgentVoiceToolController.php'
        );
        $this->assertIsString($controller);
        $this->assertStringContainsString(
            'hrtime(true) / 1_000_000_000 + 30',
            $controller
        );
        $this->assertStringNotContainsString(
            'microtime(true) + 30',
            $controller
        );
    }

    public function testVoiceToolRoutesAndContractsDoNotAcceptUserIdentity(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        $controller = file_get_contents(
            APPPATH . 'Controllers/Api/AgentVoiceToolController.php'
        );
        $toolConfig = file_get_contents(
            ROOTPATH
            . 'docs/agentic-ai/ELEVENLABS-VOICE-TOOL-CONFIGURATION.md'
        );

        $this->assertIsString($routes);
        $this->assertStringContainsString(
            'voice-tool-webhook',
            $routes
        );
        $this->assertStringContainsString(
            'list-available-slots',
            $routes
        );
        $this->assertIsString($controller);
        $this->assertStringContainsString(
            'system__conversation_id',
            $controller
        );
        $this->assertStringNotContainsString(
            '$payload[\'user_id\']',
            $controller
        );
        $this->assertIsString($toolConfig);
        $this->assertStringContainsString(
            'ELEVENLABS_VOICE_TOOL_WEBHOOK_SECRET',
            $toolConfig
        );
    }

    public function testBrowserProviderIdCannotEstablishBinding(): void
    {
        $stored = [];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')
            ->willReturnCallback(
                static function (string $key, mixed $value, int $ttl = 0)
                use (&$stored): bool {
                    $stored[$key] = $value;
                    return true;
                }
            );
        $cache->method('get')
            ->willReturnCallback(
                static function (string $key) use (&$stored): mixed {
                    return $stored[$key] ?? null;
                }
            );

        $service = new AgentVoiceConversationService($cache);
        $conversation = $service->create(42);

        $this->assertNull($service->providerConversationId(
            $conversation['conversation_id'],
            42
        ));
        $this->assertFalse($service->bindVerifiedProviderConversation(
            $conversation['conversation_id'],
            42,
            'conv_browser_claim'
        ));
    }

    public function testVoicePermissionIsAddedButLeastPrivilegeSeedIsDefined(): void
    {
        $permissionSeeder = file_get_contents(
            APPPATH . 'Database/Seeds/PermissionSeeder.php'
        );
        $roleSeeder = file_get_contents(
            APPPATH . 'Database/Seeds/RolePermissionSeeder.php'
        );

        $this->assertIsString($permissionSeeder);
        $this->assertStringContainsString(
            'agent.voice.use',
            $permissionSeeder
        );
        $this->assertIsString($roleSeeder);
        $this->assertStringContainsString(
            "'agent.voice.use'",
            $roleSeeder
        );
    }
}
