<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\McpAuditReportingService;
use RuntimeException;
use Throwable;

class McpAuditReportingController extends BaseController
{
    private McpAuditReportingService $reportingService;

    public function __construct(
        ?McpAuditReportingService $reportingService = null
    ) {
        $this->reportingService = $reportingService
            ?? new McpAuditReportingService();
    }

    public function toolLogs()
    {
        return $this->retrieveLogs('tool');
    }

    public function authLogs()
    {
        return $this->retrieveLogs('auth');
    }

    private function retrieveLogs(string $type)
    {
        try {
            $filters = $this->request->getGet();

            $result = $type === 'tool'
                ? $this->reportingService->getToolLogs($filters)
                : $this->reportingService->getAuthLogs($filters);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'MCP audit logs retrieved successfully.',
                'data' => $result['data']['items'] ?? [],
                'pagination' => $result['data']['pagination'] ?? [],
            ]);
        } catch (RuntimeException $exception) {
            $statusCode = (int) $exception->getCode();

            if (! in_array($statusCode, [
                401,
                422,
                429,
                500,
                503,
            ], true)) {
                $statusCode = 502;
            }

            log_message(
                'error',
                'MCP audit reporting request failed. Type: {type}, Status: {status}',
                [
                    'type' => $type,
                    'status' => $statusCode,
                ]
            );

            $message = match ($statusCode) {
                401 => 'MCP audit reporting authentication failed.',
                422 => $exception->getMessage(),
                429 => 'Too many audit reporting requests.',
                503 => 'MCP audit reporting service is not configured.',
                default => 'Unable to retrieve MCP audit logs.',
            };

            return $this->response
                ->setStatusCode($statusCode)
                ->setJSON([
                    'success' => false,
                    'message' => $message,
                ]);
        } catch (Throwable $exception) {
            log_message(
                'error',
                'Unexpected MCP audit reporting error. Type: {type}',
                ['type' => $type]
            );

            return $this->response
                ->setStatusCode(500)
                ->setJSON([
                    'success' => false,
                    'message' => 'An unexpected error occurred.',
                ]);
        }
    }
}