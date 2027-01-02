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
}
