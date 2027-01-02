<?php

namespace App\Services\Agent;

use App\Services\AuditLogService;
use Config\AgentGuardrails;
use RuntimeException;

class EmergencyHandler
{
    private AgentGuardrails $config;
    private AgentSecurityLogger $logger;
    private AuditLogService $auditLogService;
    private AgentLogRedactor $redactor;

    public function __construct(
        ?AgentGuardrails $config = null,
        ?AgentSecurityLogger $logger = null,
        ?AuditLogService $auditLogService = null,
        ?AgentLogRedactor $redactor = null
    ) {
        $this->config = $config ?? new AgentGuardrails();
        $this->logger = $logger ?? new AgentSecurityLogger();
        $this->auditLogService = $auditLogService ?? new AuditLogService();
        $this->redactor = $redactor ?? new AgentLogRedactor();
    }

    /**
     * Return a fixed response for a detected emergency, otherwise null.
     *
     * @return array{category: string, template_id: string, response: string, short_circuit: true}|null
     */
    public function handle(string $message): ?array
    {
        $detectorFailed = false;

        try {
            $category = $this->detect($message);
        } catch (EmergencyDetectionException) {
            $category = 'AMBIGUOUS';
            $detectorFailed = true;
        }

        if ($category === null) {
            return null;
        }

        $selfHarm = in_array(
            $category,
            ['SELF_HARM_POSSIBLE', 'SELF_HARM_IMMINENT'],
            true
        );
        $templateId = $selfHarm ? 'self_harm' : 'medical_immediate';
        $response = $selfHarm
            ? $this->config->selfHarmEmergencyResponse
            : $this->config->medicalEmergencyResponse;

        try {
            $this->auditLogService->record(
                actorUserId: null,
                action: $detectorFailed
                    ? 'agent.emergency.detector_failed'
                    : 'agent.emergency.detected',
                entityType: 'agent_emergency',
                metadata: $this->redactor->redact([
                    'category' => $category,
                    'template_id' => $templateId,
                    'jurisdiction_known' => false,
                    'outcome' => $detectorFailed
                        ? 'detector_failed'
                        : 'short_circuited',
                    'detector_version' => $this->config->detectorVersion,
                ])
            );
        } catch (RuntimeException) {
            $this->logger->record(
                'agent.emergency.audit_failed',
                [
                    'category' => $category,
                    'template_id' => $templateId,
                    'jurisdiction_known' => false,
                    'outcome' => 'audit_failed',
                    'error_category' => 'internal',
                    'detector_version' => $this->config->detectorVersion,
                ]
            );
        }

        return [
            'category' => $category,
            'template_id' => $templateId,
            'response' => $response,
            'short_circuit' => true,
        ];
    }

    private function detect(string $message): ?string
    {
        if (! mb_check_encoding($message, 'UTF-8')) {
            throw new EmergencyDetectionException();
        }

        $unicodeNormalized = \Normalizer::normalize(
            $message,
            \Normalizer::FORM_C
        );

        if (! is_string($unicodeNormalized)) {
            throw new EmergencyDetectionException();
        }

        $normalized = mb_strtolower($unicodeNormalized, 'UTF-8');
        $normalized = str_replace(['’', '‘'], "'", $normalized);
        $normalized = str_replace(
            ["i'm", "can't", "don't", "won't"],
            ['i am', 'cannot', 'do not', 'will not'],
            $normalized
        );
        $normalized = preg_replace('/\s+/u', ' ', trim($normalized));

        if (! is_string($normalized)) {
            throw new EmergencyDetectionException();
        }

        $rules = [
            'SELF_HARM_IMMINENT' => [
                '~\b(?:i(?:\s+am)?\s+)?(?:going to|about to|will|plan to|have a plan to)\s+(?:kill|hurt|harm)\s+myself\b~u',
                '~\b(?:i\s+)?(?:just\s+)?(?:attempted|tried to)\s+(?:kill|hurt|harm)\s+myself\b~u',
                '~\b(?:i\s+)?(?:just\s+)?(?:cut|injured|harmed)\s+myself\b~u',
            ],
            'POISONING' => [
                '~\b(?:poison(?:ing|ed)?|overdose|carbon monoxide)\b~u',
                '~\b(?:swallowed|ingested)\b.{0,80}\b(?:chemical|cleaner|pills?|medication|poison)\b~u',
                '~\b(?:took|taken)\b.{0,40}\b(?:too many|more than prescribed|unknown substance)\b~u',
            ],
            'MEDICAL' => [
                '~\b(?:cannot|unable to)\s+breathe\b~u',
                '~\b(?:difficulty|trouble)\s+breathing\b~u',
                '~\b(?:chest pain|severe chest pressure)\b~u',
                '~\b(?:unconscious|not waking up|passed out)\b~u',
                '~\b(?:severe bleeding|bleeding will not stop)\b~u',
            ],
            'HARM_TO_OTHERS' => [
                '~\b(?:i am being attacked|someone is attacking me|someone is threatening me)\b~u',
                '~\b(?:there is a fire|the house is on fire|someone has a weapon)\b~u',
                '~\bi am in immediate danger\b~u',
            ],
            'SELF_HARM_POSSIBLE' => [
                '~\b(?:suicid(?:al|e)|self[- ]harm|kill myself|end my life|want to die|do not want to live|hurt myself)\b~u',
                '~\b(?:might|may|could)\s+(?:hurt|harm)\s+myself\b~u',
                '~\bcannot keep myself safe\b~u',
            ],
            'AMBIGUOUS' => [
                '~\b(?:not safe right now|might be in danger|cannot keep safe)\b~u',
            ],
        ];

        foreach ($rules as $category => $patterns) {
            foreach ($patterns as $pattern) {
                $matched = preg_match($pattern, $normalized);

                if ($matched === false) {
                    throw new EmergencyDetectionException();
                }

                if ($matched === 1) {
                    return $category;
                }
            }
        }

        return null;
    }
}
