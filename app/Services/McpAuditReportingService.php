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
        $this->serviceSecret = (string) env('MCP_AUDIT_REPORT_SECRET', '');

        if (
            $this->serviceSecret === ''
            || strlen($this->serviceSecret) < 32
        ) {
            throw new RuntimeException(
                'MCP audit reporting service is not configured correctly.'
            );
        }

        $this->baseUrl = self::normalizeBaseUrl(
            (string) env(
                'MCP_AUDIT_REPORT_URL',
                'http://127.0.0.1:8001'
            )
        );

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
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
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

            return $this->decodeResponse($response, $httpStatus);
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

    private static function normalizeBaseUrl(string $baseUrl): string
    {
        $baseUrl = trim($baseUrl);
        $parts = parse_url($baseUrl);

        if (
            ! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
        ) {
            throw new RuntimeException(
                'MCP audit reporting URL is invalid.'
            );
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException(
                'MCP audit reporting URL must use HTTP or HTTPS.'
            );
        }

        if ($scheme === 'http' && ! self::isLoopbackHost($host)) {
            throw new RuntimeException(
                'MCP audit reporting URL must use HTTPS unless it targets loopback.'
            );
        }

        return rtrim($baseUrl, '/');
    }

    private static function isLoopbackHost(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }

        if (
            filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        ) {
            return str_starts_with($host, '127.');
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && inet_pton($host) === inet_pton('::1');
    }

    private function decodeResponse(
        string $response,
        int $httpStatus
    ): array {
        $decodedObject = json_decode($response);

        if (! ($decodedObject instanceof \stdClass)) {
            throw new RuntimeException(
                'MCP audit reporting service returned an invalid response.'
            );
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            $message = $decodedObject->detail
                ?? $decodedObject->message
                ?? 'MCP audit reporting request failed.';

            throw new RuntimeException(
                is_string($message)
                    ? $message
                    : 'MCP audit reporting request failed.',
                $httpStatus
            );
        }

        if (($decodedObject->success ?? false) !== true) {
            throw new RuntimeException(
                'MCP audit reporting request was unsuccessful.',
                $httpStatus
            );
        }

        if (! $this->hasExpectedResponseShape($decodedObject)) {
            throw new RuntimeException(
                'MCP audit reporting service returned an invalid response.',
                $httpStatus
            );
        }

        $decoded = json_decode($response, true);

        if (! is_array($decoded)) {
            throw new RuntimeException(
                'MCP audit reporting service returned an invalid response.',
                $httpStatus
            );
        }

        return $decoded;
    }

    private function hasExpectedResponseShape(
        \stdClass $response
    ): bool {
        if (
            ! isset($response->data)
            || ! ($response->data instanceof \stdClass)
            || ! isset($response->data->items)
            || ! is_array($response->data->items)
            || ! array_is_list($response->data->items)
            || ! isset($response->data->pagination)
            || ! ($response->data->pagination instanceof \stdClass)
        ) {
            return false;
        }

        foreach ($response->data->items as $item) {
            if (! ($item instanceof \stdClass)) {
                return false;
            }
        }

        $pagination = $response->data->pagination;

        foreach (['page', 'per_page', 'total', 'total_pages'] as $field) {
            if (
                ! property_exists($pagination, $field)
                || ! is_int($pagination->{$field})
            ) {
                return false;
            }
        }

        return $pagination->page >= 1
            && $pagination->per_page >= 1
            && $pagination->per_page <= 100
            && $pagination->total >= 0
            && $pagination->total_pages >= 0
            && $pagination->total_pages === (int) ceil(
                $pagination->total / $pagination->per_page
            );
    }
}