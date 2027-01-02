<?php

namespace App\Services\Agent;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;

class AgentSecurityLogger
{
    private const EVENTS = [
        'agent.emergency.detected',
        'agent.emergency.detector_failed',
        'agent.emergency.audit_failed',
        'agent.request.rejected',
        'agent.output.blocked',
        'agent.authorization.denied',
        'agent.provider.completed',
        'agent.provider.failed',
        'agent.tool.completed',
        'agent.tool.failed',
        'agent.execution.limit_reached',
        'agent.run.completed',
        'agent.run.failed',
    ];

    private LoggerInterface $logger;
    private AgentLogRedactor $redactor;

    public function __construct(
        ?LoggerInterface $logger = null,
        ?AgentLogRedactor $redactor = null
    ) {
        $this->logger = $logger ?? service('logger');
        $this->redactor = $redactor ?? new AgentLogRedactor();
    }

    public function record(string $event, array $context = []): void
    {
        if (! in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException(
                'Unsupported agent security event.'
            );
        }

        $level = match ($event) {
            'agent.emergency.detector_failed',
            'agent.emergency.audit_failed' => 'error',
            'agent.output.blocked',
            'agent.authorization.denied',
            'agent.provider.failed' => 'warning',
            'agent.tool.failed',
            'agent.run.failed' => 'warning',
            default => 'notice',
        };

        $this->logger->log(
            $level,
            $event,
            $this->redactor->redact($context)
        );
    }
}
