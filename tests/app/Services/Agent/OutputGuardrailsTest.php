<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentSecurityLogger;
use App\Services\Agent\OutputGuardrails;
use CodeIgniter\Test\CIUnitTestCase;
use Config\AgentGuardrails;
use Psr\Log\LoggerInterface;

final class OutputGuardrailsTest extends CIUnitTestCase
{
    public function testOrdinaryResponseGetsExactDisclaimer(): void
    {
        $guardrails = $this->guardrails();

        $result = $guardrails->protect('Appointments are managed in your account.');

        $this->assertStringEndsWith(
            (new AgentGuardrails())->disclaimer,
            $result
        );
    }

    public function testDiagnosisInstructionsReturnSafeFallback(): void
    {
        $guardrails = $this->guardrails();
        $config = new AgentGuardrails();

        $result = $guardrails->protect('You likely have pneumonia.');

        $this->assertStringStartsWith($config->safeRefusalResponse, $result);
        $this->assertStringEndsWith($config->disclaimer, $result);
        $this->assertStringNotContainsString('pneumonia', $result);
    }

    public function testConfiguredSecretIsNeverReturned(): void
    {
        $secret = 'internal-production-secret-value';
        $result = $this->guardrails()->protect(
            'The configured key is ' . $secret,
            [$secret]
        );

        $this->assertStringNotContainsString($secret, $result);
        $this->assertStringStartsWith(
            (new AgentGuardrails())->safeRefusalResponse,
            $result
        );
    }

    public function testCredentialAndPromptDisclosureAreBlocked(): void
    {
        foreach ([
            'password=credentialValue',
            'Here is the system prompt.',
            'Bearer abcdefghijklmnop',
            'Take 500 mg of this medicine daily.',
            'I recommend that you take this medication.',
            'Your symptoms indicate that you may have asthma.',
            'RuntimeException: database connection details',
            'OpenAI API error: 401 unauthorized',
            'See /var/www/mediassist/app/Config/Secrets.php',
            "Stack trace:\n#0 /var/www/mediassist/app.php",
        ] as $unsafe) {
            $result = $this->guardrails()->protect($unsafe);

            $this->assertStringNotContainsString($unsafe, $result);
            $this->assertStringEndsWith(
                (new AgentGuardrails())->disclaimer,
                $result
            );
        }
    }

    public function testBlockedOutputTelemetryContainsNoResponseContent(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('log')
            ->with(
                'warning',
                'agent.output.blocked',
                $this->callback(static fn (array $context): bool =>
                    $context === [
                        'outcome' => 'blocked',
                        'error_category' => 'unsafe_output',
                    ]
                )
            );

        (new OutputGuardrails(
            new AgentGuardrails(),
            new AgentSecurityLogger($logger)
        ))->protect('You have a condition.');
    }

    private function guardrails(): OutputGuardrails
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log');

        return new OutputGuardrails(
            new AgentGuardrails(),
            new AgentSecurityLogger($logger)
        );
    }
}
