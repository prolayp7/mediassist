<?php

namespace App\Services\Agent;

class AgentLogRedactor
{
    private const SAFE_VALUES = [
        'category' => [
            'MEDICAL',
            'POISONING',
            'SELF_HARM_POSSIBLE',
            'SELF_HARM_IMMINENT',
            'HARM_TO_OTHERS',
            'AMBIGUOUS',
        ],
        'template_id' => [
            'medical_immediate',
            'self_harm',
        ],
        'outcome' => [
            'short_circuited',
            'detector_failed',
            'audit_failed',
            'rejected',
            'blocked',
            'denied',
            'completed',
            'provider_failed',
        ],
        'error_category' => [
            'invalid_request',
            'unsupported_content_type',
            'oversized_request',
            'invalid_json',
            'invalid_structure',
            'auth_required',
            'forbidden',
            'detector_failure',
            'unsafe_output',
            'internal',
            'invalid_configuration',
            'authentication_failure',
            'rate_limit',
            'provider_timeout',
            'provider_unavailable',
            'invalid_provider_response',
            'local_validation_failure',
            'transport_failure',
            'invalid_request',
        ],
    ];

    /**
     * Keep only content-free operational fields with constrained values.
     *
     * @return array<string, bool|int|string>
     */
    public function redact(array $context): array
    {
        $safe = [];

        foreach ($context as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if (isset(self::SAFE_VALUES[$key])) {
                if (
                    is_string($value)
                    && in_array($value, self::SAFE_VALUES[$key], true)
                ) {
                    $safe[$key] = $value;
                }

                continue;
            }

            if ($key === 'jurisdiction_known' && is_bool($value)) {
                $safe[$key] = $value;
                continue;
            }

            if (
                in_array(
                    $key,
                    ['request_bytes', 'duration_ms', 'retry_count'],
                    true
                )
                && is_int($value)
                && $value >= 0
                && ($key !== 'retry_count' || $value <= 1)
            ) {
                $safe[$key] = $value;
                continue;
            }

            if (
                $key === 'http_status'
                && is_int($value)
                && $value >= 100
                && $value <= 599
            ) {
                $safe[$key] = $value;
                continue;
            }

            if (
                $key === 'detector_version'
                && is_string($value)
                && preg_match('/^c3a-[A-Za-z0-9._-]{1,24}$/D', $value) === 1
            ) {
                $safe[$key] = $value;
                continue;
            }

            if (
                $key === 'content_type'
                && is_string($value)
                && in_array(
                    $value,
                    ['application/json', 'unsupported'],
                    true
                )
            ) {
                $safe[$key] = $value;
            }
        }

        return $safe;
    }
}
