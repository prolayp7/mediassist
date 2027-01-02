<?php

namespace App\Services\Agent;

use Config\AgentGuardrails;
use JsonException;
use LogicException;
use stdClass;
use CodeIgniter\HTTP\RequestInterface;

class AgentRequestValidator
{
    private AgentGuardrails $config;

    public function __construct(?AgentGuardrails $config = null)
    {
        $this->config = $config ?? new AgentGuardrails();

        if ($this->config->maxRequestBytes < 1) {
            throw new LogicException('Agent request size configuration is invalid.');
        }
    }

    /**
     * Decode a JSON object without logging or otherwise retaining its body.
     *
     * @return array<string, mixed>
     */
    public function decodeJsonObject(RequestInterface $request): array
    {
        $contentType = trim($request->getHeaderLine('Content-Type'));
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        if ($mediaType !== 'application/json') {
            throw new AgentRequestValidationException(
                'unsupported_content_type',
                'Unsupported request format.'
            );
        }

        $contentLength = trim($request->getHeaderLine('Content-Length'));

        if (
            $contentLength !== ''
            && (!ctype_digit($contentLength)
                || (int) $contentLength > $this->config->maxRequestBytes)
        ) {
            throw new AgentRequestValidationException(
                ctype_digit($contentLength) ? 'oversized_request' : 'invalid_structure',
                ctype_digit($contentLength)
                    ? 'Request is too large.'
                    : 'Invalid request structure.'
            );
        }

        $body = $request->getBody();

        if (strlen($body) > $this->config->maxRequestBytes) {
            throw new AgentRequestValidationException(
                'oversized_request',
                'Request is too large.'
            );
        }

        try {
            $decoded = json_decode(
                $body,
                false,
                32,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new AgentRequestValidationException(
                'invalid_json',
                'Malformed JSON request.'
            );
        }

        if (! $decoded instanceof stdClass) {
            throw new AgentRequestValidationException(
                'invalid_structure',
                'Invalid request structure.'
            );
        }

        return $this->normalizeObject($decoded);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeObject(stdClass $object): array
    {
        $result = [];

        foreach (get_object_vars($object) as $key => $value) {
            $normalizedKey = $this->normalizeSafeString($key);

            if (array_key_exists($normalizedKey, $result)) {
                throw new AgentRequestValidationException(
                    'invalid_structure',
                    'Invalid request structure.'
                );
            }

            $result[$normalizedKey] = $this->normalizeValue($value);
        }

        return $result;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return $this->normalizeObject($value);
        }

        if (is_array($value)) {
            return array_map(
                fn (mixed $item): mixed => $this->normalizeValue($item),
                $value
            );
        }

        if (is_string($value)) {
            return $this->normalizeSafeString($value);
        }

        return $value;
    }

    private function normalizeSafeString(string $value): string
    {
        if (
            ! mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
        ) {
            throw new AgentRequestValidationException(
                'invalid_structure',
                'Invalid request structure.'
            );
        }

        $normalized = \Normalizer::normalize(
            $value,
            \Normalizer::FORM_C
        );

        if (! is_string($normalized)) {
            throw new AgentRequestValidationException(
                'invalid_structure',
                'Invalid request structure.'
            );
        }

        return $normalized;
    }
}
