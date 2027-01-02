<?php

namespace Tests\App\Services\Agent;

use App\Exceptions\AuthorizationException;
use App\Services\Agent\AgentRequestSecurityService;
use App\Services\AuthorizationService;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Test\CIUnitTestCase;

final class AgentRequestSecurityServiceTest extends CIUnitTestCase
{
    public function testUsesOnlyAuthenticatedServerContextAndExistingRbac(): void
    {
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects($this->once())
            ->method('hasPermission')
            ->with(42, 'agent.voice.use')
            ->willReturn(true);

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())
            ->method('getServer')
            ->with('AUTHENTICATED_USER_ID')
            ->willReturn(42);

        $this->assertSame(
            42,
            (new AgentRequestSecurityService($authorization))
                ->requirePermission($request, 'agent.voice.use')
        );
    }

    public function testMissingTrustedIdentityIsRejected(): void
    {
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects($this->never())->method('hasPermission');

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())
            ->method('getServer')
            ->with('AUTHENTICATED_USER_ID')
            ->willReturn(null);

        $this->expectException(AuthorizationException::class);

        (new AgentRequestSecurityService($authorization))
            ->requirePermission($request, 'agent.voice.use');
    }

    public function testPermissionDenialIsRejected(): void
    {
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects($this->once())
            ->method('hasPermission')
            ->with(42, 'agent.voice.use')
            ->willReturn(false);

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())
            ->method('getServer')
            ->with('AUTHENTICATED_USER_ID')
            ->willReturn(42);

        $this->expectException(AuthorizationException::class);

        (new AgentRequestSecurityService($authorization))
            ->requirePermission($request, 'agent.voice.use');
    }

    public function testNonAgentPermissionCannotBeUsedAsAgentAuthorization(): void
    {
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects($this->never())->method('hasPermission');

        $request = $this->createStub(RequestInterface::class);

        $this->expectException(\InvalidArgumentException::class);

        (new AgentRequestSecurityService($authorization))
            ->requirePermission($request, 'patients.view');
    }
}
