<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentSecurityLogger;
use CodeIgniter\Test\CIUnitTestCase;
use Psr\Log\LoggerInterface;

final class AgentSecurityLoggerTest extends CIUnitTestCase
{
    public function testPiiHealthAndCredentialValuesAreExcludedFromLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                'notice',
                'agent.request.rejected',
                $this->callback(static fn (array $context): bool =>
                    $context === [
                        'outcome' => 'rejected',
                        'content_type' => 'application/json',
                    ]
                )
            );

        (new AgentSecurityLogger($logger))->record(
            'agent.request.rejected',
            [
                'outcome' => 'rejected',
                'content_type' => 'application/json',
                'name' => 'Avery Patient',
                'email' => 'avery@example.test',
                'phone' => '+1-555-0100',
                'patient_id' => 741,
                'symptoms' => 'chest pain',
                'transcript' => 'private conversation text',
                'access_token' => 'secret-access-token',
                'request_body' => '{"message":"private health details"}',
            ]
        );
    }

    public function testToolTelemetryKeepsOnlyAllowlistedMetadata(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                'notice',
                'agent.tool.completed',
                $this->callback(static fn (array $context): bool =>
                    $context === [
                        'tool_name' => 'get_my_consultations',
                        'tool_category' => 'read',
                        'outcome' => 'tool_completed',
                        'duration_ms' => 17,
                    ]
                )
            );

        (new AgentSecurityLogger($logger))->record(
            'agent.tool.completed',
            [
                'tool_name' => 'get_my_consultations',
                'tool_category' => 'read',
                'outcome' => 'tool_completed',
                'duration_ms' => 17,
                'arguments' => ['patient_id' => 42],
                'result' => ['reason_for_visit' => 'private clinical text'],
                'thought_signature' => 'opaque-provider-state',
            ]
        );
    }
}
