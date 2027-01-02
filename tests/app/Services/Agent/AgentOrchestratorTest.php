<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\{AgentContinuationState,AgentOrchestrationException,AgentOrchestrator,AgentExecutionDeadline,AgentProviderInterface,AgentSecurityLogger,AgentToolArgumentValidator,AgentToolExecutor,AgentToolInterface,AgentToolRegistry,AgentToolResultValidator,EmergencyHandler,OutputGuardrails};
use App\Services\{AuditLogService,AuthorizationService};
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Test\CIUnitTestCase;
use Config\AgentOrchestration as AgentOrchestrationConfig;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class AgentOrchestratorTest extends CIUnitTestCase
{
    public function testNormalTextResponseIsGuarded(): void
    {
        $provider = new ScriptedAgentProvider([$this->textResponse('Hello.')]);
        $orchestrator = $this->orchestrator($provider);

        $result = $orchestrator->run($this->authenticatedRequest(), 'Hello.');

        $this->assertStringStartsWith('Hello.', $result['message']);
        $this->assertStringContainsString(
            'General information only.',
            $result['message']
        );
        $this->assertSame(1, $result['model_request_count']);
        $this->assertSame(0, $result['tool_call_count']);
        $this->assertSame(0, $provider->requests[0]['max_retries']);
        $this->assertLessThanOrEqual(
            12,
            $provider->requests[0]['timeout_seconds']
        );
    }

    public function testOneToolCallContinuesWithMatchingSafeResponse(): void
    {
        $tool = new OrchestratorTestTool();
        $provider = new ScriptedAgentProvider([
            $this->toolResponse([$this->call('call-1')]),
            $this->textResponse('The requested information is available.'),
        ]);
        $orchestrator = $this->orchestrator($provider, [$tool]);

        $result = $orchestrator->run(
            $this->authenticatedRequest(),
            'Please check this.'
        );

        $this->assertSame(1, $tool->executionCount);
        $this->assertSame(2, $result['model_request_count']);
        $this->assertSame(1, $result['tool_call_count']);
        $this->assertArrayHasKey(
            'continuation',
            $provider->requests[1]
        );
        $this->assertSame(
            [
                [
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'response' => ['value' => 'safe'],
                ],
            ],
            $provider->requests[1]['tool_responses']
        );
    }

    public function testMultipleCallsExecuteSequentially(): void
    {
        $order = [];
        $first = new OrchestratorTestTool(order: $order);
        $second = new OrchestratorTestTool('other_read', order: $order);
        $provider = new ScriptedAgentProvider([
            $this->toolResponse([
                $this->call('call-1'),
                $this->call('call-2', 'other_read'),
            ]),
            $this->textResponse('The requested information is available.'),
        ]);

        $result = $this->orchestrator($provider, [$first, $second])
            ->run($this->authenticatedRequest(), 'Check both items.');

        $this->assertSame(['sample_read', 'other_read'], $order);
        $this->assertSame(2, $result['tool_call_count']);
        $this->assertSame(
            ['call-1', 'call-2'],
            array_column($provider->requests[1]['tool_responses'], 'id')
        );
    }

    public function testMoreThanThreeCallsAreRejectedBeforeExecution(): void
    {
        $tool = new OrchestratorTestTool();
        $calls = [];
        for ($index = 1; $index <= 4; $index++) {
            $calls[] = $this->call('call-' . $index);
        }
        $provider = new ScriptedAgentProvider([$this->toolResponse($calls)]);

        $exception = $this->orchestrationException(
            fn () => $this->orchestrator($provider, [$tool])
                ->run($this->authenticatedRequest(), 'Use tools.')
        );

        $this->assertSame(
            AgentOrchestrationException::EXECUTION_LIMIT,
            $exception->category()
        );
        $this->assertSame(0, $tool->executionCount);
    }

    public function testTotalToolCallLimitRejectsTheWholeNextBatch(): void
    {
        $tool = new OrchestratorTestTool();
        $provider = new ScriptedAgentProvider([
            $this->toolResponse([
                $this->call('one-1'),
                $this->call('one-2'),
                $this->call('one-3'),
            ]),
            $this->toolResponse([
                $this->call('two-1'),
                $this->call('two-2'),
                $this->call('two-3'),
            ]),
            $this->toolResponse([
                $this->call('three-1'),
                $this->call('three-2'),
                $this->call('three-3'),
            ]),
        ]);

        $exception = $this->orchestrationException(
            fn () => $this->orchestrator($provider, [$tool])
                ->run($this->authenticatedRequest(), 'Use tools.')
        );

        $this->assertSame(
            AgentOrchestrationException::EXECUTION_LIMIT,
            $exception->category()
        );
        $this->assertSame(6, $tool->executionCount);
        $this->assertCount(3, $provider->requests);
    }

    public function testMaximumModelRequestsStopsBeforeExecutingLastToolBatch(): void
    {
        $tool = new OrchestratorTestTool();
        $responses = [];
        for ($index = 1; $index <= 6; $index++) {
            $responses[] = $this->toolResponse([
                $this->call('call-' . $index),
            ]);
        }
        $provider = new ScriptedAgentProvider($responses);

        $exception = $this->orchestrationException(
            fn () => $this->orchestrator($provider, [$tool])
                ->run($this->authenticatedRequest(), 'Use tools.')
        );

        $this->assertSame(
            AgentOrchestrationException::EXECUTION_LIMIT,
            $exception->category()
        );
        $this->assertCount(6, $provider->requests);
        $this->assertSame(5, $tool->executionCount);
    }

    public function testOverallDeadlineRejectsLateProviderResponse(): void
    {
        $now = 0.0;
        $provider = new ScriptedAgentProvider(
            [$this->textResponse('Too late.')],
            static function () use (&$now): void {
                $now += 30.1;
            }
        );

        $exception = null;
        try {
            $this->orchestrator(
                $provider,
                clock: static function () use (&$now): float {
                    return $now;
                }
            )->run($this->authenticatedRequest(), 'Hello.');
        } catch (AgentOrchestrationException $caught) {
            $exception = $caught;
        }

        $this->assertSame(30.1, $now);
        $this->assertInstanceOf(AgentOrchestrationException::class, $exception);
        $this->assertSame(
            AgentOrchestrationException::EXECUTION_LIMIT,
            $exception->category()
        );
        $this->assertSame(
            AgentOrchestrationException::EXECUTION_LIMIT,
            $exception->category()
        );
    }

    public function testUnknownToolDoesNotExecuteAndFailedToolDoesNotContinue(): void
    {
        $tool = new OrchestratorTestTool();
        $unknownProvider = new ScriptedAgentProvider([
            $this->toolResponse([$this->call('call-1', 'not_registered')]),
            $this->textResponse('Must not be reached.'),
        ]);
        $unknownException = $this->orchestrationException(
            fn () => $this->orchestrator($unknownProvider, [$tool])
                ->run($this->authenticatedRequest(), 'Call unknown.')
        );
        $this->assertSame(
            AgentOrchestrationException::TOOL_FAILURE,
            $unknownException->category()
        );
        $this->assertSame(0, $tool->executionCount);
        $this->assertCount(1, $unknownProvider->requests);

        $failingTool = new OrchestratorTestTool(
            onExecute: static function (): never {
                throw new RuntimeException('private internal error');
            }
        );
        $failedProvider = new ScriptedAgentProvider([
            $this->toolResponse([$this->call('call-2')]),
            $this->textResponse('Must not claim success.'),
        ]);
        $failedException = $this->orchestrationException(
            fn () => $this->orchestrator($failedProvider, [$failingTool])
                ->run($this->authenticatedRequest(), 'Call a failing tool.')
        );
        $this->assertSame(
            AgentOrchestrationException::TOOL_FAILURE,
            $failedException->category()
        );
        $this->assertStringNotContainsString(
            'private internal error',
            $failedException->getMessage()
        );
        $this->assertCount(1, $failedProvider->requests);
    }

    public function testToolDeadlineReturnsTimeoutAndStopsTheRun(): void
    {
        $now = 0.0;
        $tool = new OrchestratorTestTool(
            onExecute: static function () use (&$now): void {
                $now += 5.1;
            }
        );
        $provider = new ScriptedAgentProvider([
            $this->toolResponse([$this->call('call-timeout')]),
            $this->textResponse('Must not claim success.'),
        ]);

        $exception = null;
        try {
            $this->orchestrator(
                $provider,
                [$tool],
                clock: static function () use (&$now): float {
                    return $now;
                }
            )->run($this->authenticatedRequest(), 'Check my consultation.');
        } catch (AgentOrchestrationException $caught) {
            $exception = $caught;
        }

        $this->assertSame(5.1, $now);
        $this->assertInstanceOf(AgentOrchestrationException::class, $exception);
        $this->assertSame(
            AgentOrchestrationException::TOOL_TIMEOUT,
            $exception->category()
        );
        $this->assertCount(1, $provider->requests);
        $this->assertSame(1, $tool->executionCount);
    }

    public function testExternalProcessingRequiresExplicitApproval(): void
    {
        $provider = new ScriptedAgentProvider([$this->textResponse('No.')]);
        $config = new AgentOrchestrationConfig();
        $config->externalProcessingApproved = false;

        $exception = $this->orchestrationException(
            fn () => $this->orchestrator($provider, config: $config)
                ->run($this->authenticatedRequest(), 'Hello.')
        );

        $this->assertSame(
            AgentOrchestrationException::PROCESSING_NOT_APPROVED,
            $exception->category()
        );
        $this->assertCount(0, $provider->requests);
    }

    public function testFinalResponseUsesC3AOutputGuardrails(): void
    {
        $provider = new ScriptedAgentProvider([
            $this->textResponse('You should take 20 mg now.'),
        ]);

        $result = $this->orchestrator($provider)
            ->run($this->authenticatedRequest(), 'What should I take?');

        $this->assertStringNotContainsString('20 mg', $result['message']);
        $this->assertStringContainsString(
            'I cannot provide a diagnosis',
            $result['message']
        );
    }

    public function testMissingAuthenticationAndPermissionFailClosed(): void
    {
        $provider = new ScriptedAgentProvider([$this->textResponse('No.')]);
        $missingIdentity = $this->orchestrationException(
            fn () => $this->orchestrator($provider)
                ->run($this->requestWithUser(null), 'Hello.')
        );
        $this->assertSame(
            AgentOrchestrationException::AUTHENTICATION_REQUIRED,
            $missingIdentity->category()
        );
        $this->assertCount(0, $provider->requests);

        $authorization = $this->createStub(AuthorizationService::class);
        $authorization->method('hasRole')->willReturn(true);
        $authorization->method('hasPermission')->willReturn(false);
        $denied = $this->orchestrationException(
            fn () => $this->orchestrator(
                $provider,
                authorization: $authorization
            )->run($this->authenticatedRequest(), 'Hello.')
        );
        $this->assertSame(
            AgentOrchestrationException::AUTHORIZATION_DENIED,
            $denied->category()
        );
        $this->assertCount(0, $provider->requests);
    }

    private function orchestrator(
        ScriptedAgentProvider $provider,
        array $tools = [],
        ?AgentOrchestrationConfig $config = null,
        ?AuthorizationService $authorization = null,
        ?callable $clock = null
    ): AgentOrchestrator {
        $logger = new AgentSecurityLogger(
            $this->createStub(LoggerInterface::class)
        );
        if ($authorization === null) {
            $authorization = $this->createStub(AuthorizationService::class);
            $authorization->method('hasRole')->willReturn(true);
            $authorization->method('hasPermission')->willReturn(true);
        }
        $registry = new AgentToolRegistry($tools);
        $toolExecutor = new AgentToolExecutor(
            $registry,
            $authorization,
            $this->createStub(AuditLogService::class),
            $logger,
            new AgentToolArgumentValidator(),
            new AgentToolResultValidator(),
            $clock
        );
        if ($config === null) {
            $config = new AgentOrchestrationConfig();
            $config->externalProcessingApproved = true;
        }

        return new AgentOrchestrator(
            $provider,
            $registry,
            $toolExecutor,
            $authorization,
            $config,
            new EmergencyHandler(null, $logger, $this->createStub(AuditLogService::class)),
            new OutputGuardrails(null, $logger),
            $logger,
            clock: $clock
        );
    }

    private function authenticatedRequest(): RequestInterface
    {
        return $this->requestWithUser(7);
    }

    private function requestWithUser(?int $userId): RequestInterface
    {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getServer')->willReturn($userId);

        return $request;
    }

    private function textResponse(string $message): array
    {
        return [
            'message' => $message,
            'tool_calls' => [],
            'usage' => [
                'prompt_tokens' => 3,
                'completion_tokens' => 4,
            ],
            'finish_reason' => 'stop',
        ];
    }

    private function toolResponse(array $calls): array
    {
        return [
            'message' => null,
            'tool_calls' => $calls,
            'usage' => [
                'prompt_tokens' => 3,
                'completion_tokens' => 4,
            ],
            'finish_reason' => 'tool_calls',
            'continuation' => new AgentContinuationState([
                'contents' => [],
                'pending_calls' => [],
            ]),
        ];
    }

    private function call(string $id, string $name = 'sample_read'): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'arguments' => ['value' => 'safe'],
        ];
    }

    private function orchestrationException(
        callable $operation
    ): AgentOrchestrationException {
        try {
            $operation();
        } catch (AgentOrchestrationException $exception) {
            return $exception;
        }

        $this->fail('Expected the orchestration to fail safely.');
    }
}

final class ScriptedAgentProvider implements AgentProviderInterface
{
    public array $requests = [];
    private \Closure $onComplete;

    public function __construct(
        private array $responses,
        ?callable $onComplete = null
    ) {
        $this->onComplete = $onComplete === null
            ? static function (): void {
            }
            : \Closure::fromCallable($onComplete);
    }

    public function complete(array $request): array
    {
        $this->requests[] = $request;
        ($this->onComplete)();
        if ($this->responses === []) {
            throw new RuntimeException('No mock provider response remains.');
        }

        return array_shift($this->responses);
    }
}

final class OrchestratorTestTool implements AgentToolInterface
{
    public int $executionCount = 0;
    private ?array $order;

    public function __construct(
        private readonly string $toolName = 'sample_read',
        ?array &$order = null,
        private readonly mixed $onExecute = null
    ) {
        $this->order = $order;
        if ($order !== null) {
            $this->order =& $order;
        }
    }

    public function name(): string
    {
        return $this->toolName;
    }

    public function description(): string
    {
        return 'Returns a safe test result.';
    }

    public function category(): string
    {
        return 'read';
    }

    public function requiredPermission(): string
    {
        return 'appointments.view';
    }

    public function allowedRoles(): array
    {
        return ['patient'];
    }

    public function argumentSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => 'string', 'minLength' => 1],
            ],
            'required' => ['value'],
            'additionalProperties' => false,
        ];
    }

    public function resultSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => 'string', 'minLength' => 1],
            ],
            'required' => ['value'],
            'additionalProperties' => false,
        ];
    }

    public function execute(
        int $authenticatedUserId,
        array $arguments,
        AgentExecutionDeadline $deadline,
        ?string $conversationId = null
    ): array
    {
        $this->executionCount++;
        if ($this->order !== null) {
            $this->order[] = $this->toolName;
        }
        if (is_callable($this->onExecute)) {
            ($this->onExecute)();
        }

        return ['value' => 'safe'];
    }
}
