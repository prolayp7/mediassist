<?php

namespace App\Services;

use RuntimeException;
use Throwable;

class McpAuditReportingService
{
    private string $baseUrl;
    private string $serviceSecret;

    public function __construct()
    {
        $this->baseUrl = rtrim(
            (string) env('MCP_AUDIT_REPORT_URL', 'http://127.0.0.1:8001'),
            '/'
        );

        $this->serviceSecret = (string) env('MCP_AUDIT_REPORT_SECRET', '');

        if (
            $this->serviceSecret === ''
            || strlen($this->serviceSecret) < 32
        ) {
            throw new RuntimeException(
                'MCP audit reporting service is not configured correctly.'
            );
        }

        if (! extension_loaded('curl')) {
            throw new RuntimeException(
                'PHP cURL extension is not available.'
            );
        }
    }

    public function getToolLogs(array $filters = []): array
    {
        return $this->request('/internal/audit/tool-logs', $filters);
    }

    public function getAuthLogs(array $filters = []): array
    {
        return $this->request('/internal/audit/auth-logs', $filters);
    }

    private function request(string $endpoint, array $filters): array
    {
        $allowedFilters = [
            'page',
            'per_page',
            'status',
            'tool_name',
            'user_id',
            'error_category',
            'date_from',
            'date_to',
        ];

        $query = array_intersect_key(
            $filters,
            array_flip($allowedFilters)
        );

        $url = $this->baseUrl . $endpoint;

        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $curl = curl_init();

        if ($curl === false) {
            throw new RuntimeException(
                'Unable to initialize MCP reporting connection.'
            );
        }

        try {
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'X-MCP-Audit-Key: ' . $this->serviceSecret,
                ],
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
            ]);

            $response = curl_exec($curl);
            $httpStatus = (int) curl_getinfo(
                $curl,
                CURLINFO_HTTP_CODE
            );

            if ($response === false) {
                throw new RuntimeException(
                    'MCP audit reporting service is unavailable.'
                );
            }

            $decoded = json_decode($response, true);

            if (! is_array($decoded)) {
                throw new RuntimeException(
                    'MCP audit reporting service returned an invalid response.'
                );
            }

            if ($httpStatus < 200 || $httpStatus >= 300) {
                $message = $decoded['detail']
                    ?? $decoded['message']
                    ?? 'MCP audit reporting request failed.';

                throw new RuntimeException(
                    (string) $message,
                    $httpStatus
                );
            }

            if (($decoded['success'] ?? false) !== true) {
                throw new RuntimeException(
                    'MCP audit reporting request was unsuccessful.',
                    $httpStatus
                );
            }

            return $decoded;
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException(
                'Unable to retrieve MCP audit records.',
                0,
                $exception
            );
        } finally {
            curl_close($curl);
        }
    }
}