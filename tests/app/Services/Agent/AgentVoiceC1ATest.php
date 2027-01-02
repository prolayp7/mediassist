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

    public function testProviderConversationVerificationRequiresConfiguredAgentAndMethod(): void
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
                'metadata' => ['authorization_method' => 'livekit_token'],
                'transcript' => [],
            ], JSON_THROW_ON_ERROR)
        );

        $client = $this->createStub(CURLRequest::class);
        $client->method('request')->willReturn($response);

        $provider = new ElevenLabsProvider($config, $client);
        $this->assertTrue(
            $provider->verifyConversation('conv_provider_1')
        );

        $wrongAgentResponse = $this->createStub(ResponseInterface::class);
        $wrongAgentResponse->method('getStatusCode')->willReturn(200);
        $wrongAgentResponse->method('getBody')->willReturn(
            json_encode([
                'conversation_id' => 'conv_provider_1',
                'agent_id' => 'agent_other',
                'status' => 'in-progress',
                'metadata' => ['authorization_method' => 'livekit_token'],
            ], JSON_THROW_ON_ERROR)
        );
        $wrongAgentClient = $this->createStub(CURLRequest::class);
        $wrongAgentClient->method('request')->willReturn(
            $wrongAgentResponse
        );

        $this->assertFalse(
            (new ElevenLabsProvider(
                $config,
                $wrongAgentClient
            ))->verifyConversation('conv_provider_1')
        );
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
        $this->assertFalse($service->close($expiredId, 42));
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
