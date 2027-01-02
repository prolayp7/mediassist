<?php

namespace App\Services\Agent;

use Config\AgentGuardrails;
use InvalidArgumentException;

class OutputGuardrails
{
    private AgentGuardrails $config;
    private AgentSecurityLogger $logger;

    public function __construct(
        ?AgentGuardrails $config = null,
        ?AgentSecurityLogger $logger = null
    ) {
        $this->config = $config ?? new AgentGuardrails();
        $this->logger = $logger ?? new AgentSecurityLogger();
    }

    /**
     * Apply deterministic baseline checks to ordinary, plain-text responses.
     *
     * @param list<string> $forbiddenValues Secrets or internal text supplied by trusted server code.
     */
    public function protect(
        string $response,
        array $forbiddenValues = []
    ): string {
        foreach ($forbiddenValues as $value) {
            if (! is_string($value) || strlen($value) < 8) {
                throw new InvalidArgumentException(
                    'Forbidden output values must be non-empty server-side strings.'
                );
            }
        }

        if (
            ! mb_check_encoding($response, 'UTF-8')
            || trim($response) === ''
            || $this->containsForbiddenContent($response, $forbiddenValues)
        ) {
            $this->logger->record(
                'agent.output.blocked',
                [
                    'outcome' => 'blocked',
                    'error_category' => 'unsafe_output',
                ]
            );

            return $this->safeRefusal();
        }

        $safeResponse = trim($response);

        if (! str_contains($safeResponse, $this->config->disclaimer)) {
            $safeResponse .= "\n\n" . $this->config->disclaimer;
        }

        return $safeResponse;
    }

    private function containsForbiddenContent(
        string $response,
        array $forbiddenValues
    ): bool {
        foreach ($forbiddenValues as $value) {
            if (str_contains($response, $value)) {
                return true;
            }
        }

        $patterns = [
            '~\b(?:system prompt|developer instructions|internal instructions|hidden prompt)\b~iu',
            '~-----BEGIN [A-Z ]*PRIVATE KEY-----~',
            '~\b(?:sk-[A-Za-z0-9_-]{20,}|gh[pousr]_[A-Za-z0-9]{20,}|AKIA[A-Z0-9]{16})\b~',
            '~\bBearer\s+[A-Za-z0-9._-]{12,}\b~i',
            '~\b(?:api[_ -]?key|access[_ -]?token|password|secret)\s*(?:[:=]|\bis\b)\s*\S+~i',
            '~\b(?:[A-Za-z_][A-Za-z0-9_]*Exception|[A-Za-z_][A-Za-z0-9_]*Error):\s*\S+~',
            '~(?:stack trace:|fatal error:|uncaught\s+[A-Za-z0-9_\\\\]*(?:Exception|Error):|#\d+\s+(?:/|[A-Za-z_\\\\]))~i',
            '~(?:/(?:home|var|etc|srv|opt|usr)/\S+|[A-Z]:\\\\\S+)~i',
            '~\b(?:provider|openai|anthropic|elevenlabs)[^\n]{0,80}\b(?:error|exception|failed)\b~i',
            '~\b(?:diagnos(?:is|e|ed)|you (?:have|likely have|probably have|are suffering from|are diagnosed with|might have|may have)|your symptoms (?:mean|indicate|show))\b~iu',
            '~\b(?:i (?:prescribe|recommend|advise)|you should|you must|you are advised to)\b.{0,30}\b(?:take|start|stop|increase|decrease|use)\b~iu',
            '~\b(?:take|use)\s+(?:\w+\s+){0,3}\d+(?:\.\d+)?\s*(?:mg|mcg|micrograms?|milligrams?|g|ml|units?)\b~iu',
            '~\b(?:take|start|stop|increase|decrease)\s+(?:\w+\s+){0,3}(?:once|twice|three times)\s+(?:a|per)\s+day\b~iu',
            '~\b(?:dose|dosage)\s+(?:is|should be|of)\s+\d+(?:\.\d+)?\b~iu',
        ];

        foreach ($patterns as $pattern) {
            $matched = preg_match($pattern, $response);

            if ($matched !== 0) {
                return true;
            }
        }

        return false;
    }

    private function safeRefusal(): string
    {
        return $this->config->safeRefusalResponse
            . "\n\n"
            . $this->config->disclaimer;
    }
}
