<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentConversationService;
use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\Test\CIUnitTestCase;

final class AgentC2CIntegrationTest extends CIUnitTestCase
{
    public function testTransientConversationIsBoundToOwner(): void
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

        $service = new AgentConversationService($cache);
        $conversation = $service->create(42);
        $id = $conversation['conversation_id'];

        $this->assertSame('disabled', $conversation['history_storage_status']);
        $this->assertTrue($service->owns($id, 42));
        $this->assertFalse($service->owns($id, 43));
        $this->assertFalse($service->delete($id, 43));
    }

    public function testFrontendUsesTextContentAndDisablesDuplicateSubmission(): void
    {
        $javascript = file_get_contents(
            FCPATH . 'assets/js/pages/agent/assistant.js'
        );

        $this->assertIsString($javascript);
        $this->assertStringContainsString(
            'content.textContent',
            $javascript
        );
        $this->assertStringNotContainsString(
            '.innerHTML',
            $javascript
        );
        $this->assertStringContainsString(
            'if (sending)',
            $javascript
        );
        $this->assertStringContainsString(
            'sendButton.disabled =',
            $javascript
        );
    }

    public function testAgentPermissionAndRoutesAreDeclared(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        $permissionSeeder = file_get_contents(
            APPPATH . 'Database/Seeds/PermissionSeeder.php'
        );
        $roleSeeder = file_get_contents(
            APPPATH . 'Database/Seeds/RolePermissionSeeder.php'
        );

        $this->assertIsString($routes);
        $this->assertStringContainsString(
            'AgentConversationController',
            $routes
        );
        $this->assertIsString($permissionSeeder);
        $this->assertStringContainsString(
            'agent.text.use',
            $permissionSeeder
        );
        $this->assertIsString($roleSeeder);
        $this->assertStringContainsString(
            'agent.text.use',
            $roleSeeder
        );
    }
}
