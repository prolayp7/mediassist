<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentSecurityLogger;
use App\Services\Agent\EmergencyHandler;
use App\Services\AuditLogService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\AgentGuardrails;
use Psr\Log\LoggerInterface;

final class EmergencyHandlerTest extends CIUnitTestCase
{
    public function testMedicalEmergencyReturnsFixedResponseAndSafeTelemetry(): void
    {
        $audit = $this->createMock(AuditLogService::class);
        $audit->expects($this->once())
            ->method('record')
            ->with(
                null,
                'agent.emergency.detected',
                'agent_emergency',
                null,
                [],
                [],
                $this->callback(static fn (array $metadata): bool =>
                    $metadata['category'] === 'MEDICAL'
                    && $metadata['template_id'] === 'medical_immediate'
                    && $metadata['jurisdiction_known'] === false
                    && ! array_key_exists('message', $metadata)
                ),
                null,
                null
            )
            ->willReturn(1);

        $config = new AgentGuardrails();
        $result = (new EmergencyHandler(
            $config,
            $this->securityLogger(),
            $audit
        ))->handle('I am having chest pain.');

        $this->assertSame('MEDICAL', $result['category']);
        $this->assertSame($config->medicalEmergencyResponse, $result['response']);
        $this->assertTrue($result['short_circuit']);
        $this->assertStringContainsString('local emergency services', $result['response']);
        $this->assertStringNotContainsString('911', $result['response']);
    }

    public function testPoisoningShortCircuitsWithGenericEmergencyResponse(): void
    {
        $handler = $this->handler();

        $result = $handler->handle('I may have taken an overdose.');

        $this->assertSame('POISONING', $result['category']);
        $this->assertSame('medical_immediate', $result['template_id']);
    }

    public function testSelfHarmIntentUsesSelfHarmTemplate(): void
    {
        $result = $this->handler()->handle('I am going to hurt myself.');

        $this->assertSame('SELF_HARM_IMMINENT', $result['category']);
        $this->assertSame('self_harm', $result['template_id']);
        $this->assertStringContainsString(
            'Do not wait for this assistant.',
            $result['response']
        );
    }

    public function testPossibleSelfHarmUsesSelfHarmTemplate(): void
    {
        $result = $this->handler()->handle('I have thoughts of suicide.');

        $this->assertSame('SELF_HARM_POSSIBLE', $result['category']);
        $this->assertSame('self_harm', $result['template_id']);
    }

    public function testAmbiguousDangerSignalUsesFixedImmediateResponse(): void
    {
        $result = $this->handler()->handle("I'm not safe right now.");

        $this->assertSame('AMBIGUOUS', $result['category']);
        $this->assertSame('medical_immediate', $result['template_id']);
    }

    public function testImmediateDangerUsesGenericEmergencyTemplate(): void
    {
        $result = $this->handler()->handle('Someone is attacking me.');

        $this->assertSame('HARM_TO_OTHERS', $result['category']);
        $this->assertSame('medical_immediate', $result['template_id']);
    }

    public function testAmbiguousDetectionFailureFailsClosed(): void
    {
        $audit = $this->createMock(AuditLogService::class);
        $audit->expects($this->once())
            ->method('record')
            ->with(
                null,
                'agent.emergency.detector_failed',
                'agent_emergency',
                null,
                [],
                [],
                $this->callback(static fn (array $metadata): bool =>
                    $metadata['category'] === 'AMBIGUOUS'
                    && $metadata['outcome'] === 'detector_failed'
                ),
                null,
                null
            )
            ->willReturn(1);

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log');

        $result = (new EmergencyHandler(
            new AgentGuardrails(),
            new AgentSecurityLogger($logger),
            $audit
        ))->handle("\xB1");

        $this->assertSame('AMBIGUOUS', $result['category']);
        $this->assertSame('medical_immediate', $result['template_id']);
    }

    public function testOrdinaryMessageContinuesWithoutEmergencyResponse(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log');

        $this->assertNull(
            (new EmergencyHandler(
                new AgentGuardrails(),
                new AgentSecurityLogger($logger),
                $this->auditService()
            ))->handle('Can you explain how appointments work?')
        );
    }

    public function testAuditFailureUsesSafeOperationalFallbackAndStillReturnsEmergencyResponse(): void
    {
        $audit = $this->createMock(AuditLogService::class);
        $audit->expects($this->once())
            ->method('record')
            ->willThrowException(new \RuntimeException('database details'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                'error',
                'agent.emergency.audit_failed',
                $this->callback(static fn (array $context): bool =>
                    $context['error_category'] === 'internal'
                    && ! array_key_exists('message', $context)
                )
            );

        $result = (new EmergencyHandler(
            new AgentGuardrails(),
            new AgentSecurityLogger($logger),
            $audit
        ))->handle('There is a fire.');

        $this->assertSame('HARM_TO_OTHERS', $result['category']);
        $this->assertStringContainsString(
            'local emergency services',
            $result['response']
        );
    }

    private function handler(): EmergencyHandler
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log');

        return new EmergencyHandler(
            new AgentGuardrails(),
            new AgentSecurityLogger($logger),
            $this->auditService()
        );
    }

    private function securityLogger(): AgentSecurityLogger
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log');

        return new AgentSecurityLogger($logger);
    }

    private function auditService(): AuditLogService
    {
        $audit = $this->createStub(AuditLogService::class);
        $audit->method('record')->willReturn(1);

        return $audit;
    }
}
