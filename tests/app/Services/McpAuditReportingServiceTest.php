<?php

namespace Tests\App\Services;

use App\Services\McpAuditReportingService;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * @internal
 */
final class McpAuditReportingServiceTest extends CIUnitTestCase
{
    public function testAllowsHttpsAndLoopbackHttpBaseUrls(): void
    {
        $this->assertSame(
            'https://audit.internal',
            $this->normalizeBaseUrl('https://audit.internal/')
        );
        $this->assertSame(
            'http://127.0.0.1:8001',
            $this->normalizeBaseUrl('http://127.0.0.1:8001/')
        );
        $this->assertSame(
            'http://[::1]:8001',
            $this->normalizeBaseUrl('http://[::1]:8001/')
        );
    }

    public function testRejectsRemoteHttpAndCredentialBearingBaseUrls(): void
    {
        foreach ([
            'http://audit.internal',
            'http://user@localhost',
            'https://:password@audit.internal',
            'https://audit.internal/?key=synthetic',
            'ftp://audit.internal',
        ] as $url) {
            try {
                $this->normalizeBaseUrl($url);
                $this->fail('Expected the audit reporting URL to be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testAcceptsWellFormedReportingResponses(): void
    {
        $payload = [
            'success' => true,
            'data' => [
                'items' => [
                    ['id' => 1, 'status' => 'success'],
                ],
                'pagination' => [
                    'page' => 1,
                    'per_page' => 20,
                    'total' => 1,
                    'total_pages' => 1,
                ],
            ],
        ];

        $this->assertSame(
            $payload,
            $this->decodeResponse(
                json_encode($payload, JSON_THROW_ON_ERROR),
                200
            )
        );
    }

    public function testRejectsMalformedSuccessfulReportingResponses(): void
    {
        foreach ([
            '{"success":true}',
            '{"success":true,"data":{"items":{},"pagination":{}}}',
            json_encode([
                'success' => true,
                'data' => [
                    'items' => [],
                    'pagination' => [
                        'page' => 1,
                        'per_page' => 20,
                        'total' => 2,
                        'total_pages' => 2,
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ] as $response) {
            try {
                $this->decodeResponse($response, 200);
            } catch (RuntimeException $exception) {
                $this->assertSame(
                    'MCP audit reporting service returned an invalid response.',
                    $exception->getMessage()
                );

                continue;
            }

            $this->fail('Expected the malformed response to be rejected.');
        }
    }

    private function normalizeBaseUrl(string $url): string
    {
        $method = new ReflectionMethod(
            McpAuditReportingService::class,
            'normalizeBaseUrl'
        );
        $method->setAccessible(true);

        return $method->invoke(null, $url);
    }

    private function decodeResponse(string $response, int $status): array
    {
        $service = (new ReflectionClass(
            McpAuditReportingService::class
        ))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(
            McpAuditReportingService::class,
            'decodeResponse'
        );
        $method->setAccessible(true);

        return $method->invoke($service, $response, $status);
    }
}
