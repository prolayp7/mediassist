<?php

namespace Tests\App\Filters;

use App\Filters\WebPermissionFilter;
use App\Services\AuthorizationService;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class WebPermissionFilterTest extends CIUnitTestCase
{
    public function testDeniedPermissionReturnsHtml403Page(): void
    {
        $authorizationService = $this->createMock(
            AuthorizationService::class
        );
        $authorizationService->expects($this->once())
            ->method('hasPermission')
            ->with(42, 'audit.view')
            ->willReturn(false);

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())
            ->method('getServer')
            ->with('AUTHENTICATED_USER_ID')
            ->willReturn(42);

        $filter = new WebPermissionFilter($authorizationService);
        $response = $filter->before($request, ['audit.view']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString(
            "You don't have access",
            $response->getBody()
        );
        $this->assertStringNotContainsString(
            '"success"',
            $response->getBody()
        );
    }

    public function testAllowedPermissionContinuesToRoute(): void
    {
        $authorizationService = $this->createMock(
            AuthorizationService::class
        );
        $authorizationService->expects($this->once())
            ->method('hasPermission')
            ->with(42, 'audit.view')
            ->willReturn(true);

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())
            ->method('getServer')
            ->with('AUTHENTICATED_USER_ID')
            ->willReturn(42);

        $filter = new WebPermissionFilter($authorizationService);

        $this->assertNull(
            $filter->before($request, ['audit.view'])
        );
    }

    public function testMissingPermissionFailsClosed(): void
    {
        $authorizationService = $this->createMock(
            AuthorizationService::class
        );
        $authorizationService->expects($this->never())
            ->method('hasPermission');

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())
            ->method('getServer')
            ->with('AUTHENTICATED_USER_ID')
            ->willReturn(42);

        $filter = new WebPermissionFilter($authorizationService);
        $response = $filter->before($request);

        $this->assertSame(403, $response->getStatusCode());
    }
}
