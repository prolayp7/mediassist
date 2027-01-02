<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentSecurityLogger;
use App\Services\Agent\AgentToolArgumentValidator;
use App\Services\Agent\AgentExecutionDeadline;
use App\Services\Agent\AgentToolException;
use App\Services\Agent\AgentToolExecutor;
use App\Services\Agent\AgentToolInterface;
use App\Services\Agent\AgentToolRegistry;
use App\Services\Agent\AgentToolResultValidator;
use App\Services\Agent\Tools\GetConsultationStatusTool;
use App\Services\Agent\Tools\GetMyConsultationsTool;
use App\Models\DoctorProfileModel;
use App\Services\AuditLogService;
use App\Services\AppointmentService;
use App\Services\AvailabilitySlotService;
use App\Services\AuthorizationService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\AgentOrchestration as AgentOrchestrationConfig;
use Psr\Log\LoggerInterface;

final class AgentToolExecutionTest extends CIUnitTestCase
{
    public function testRegistryExposesOnlyExplicitlyRegisteredTools(): void
    {
        $tool = new RecordingAgentTool();
        $registry = new AgentToolRegistry([$tool]);

        $this->assertSame($tool, $registry->get('sample_read'));
        $this->assertNull($registry->get('unknown_tool'));
        $this->assertTrue($registry->isDisabled('create_booking_request'));
        $this->assertTrue($registry->isDisabled('cancel_consultation'));
        $this->assertTrue($registry->isDisabled('search_knowledge_base'));
        $this->assertSame(['sample_read'], array_column(
            $registry->functionDeclarations(),
            'name'
        ));
    }

    public function testServiceRegistryDoesNotAdvertisePausedOrMutationTools(): void
    {
        $registry = \Config\Services::agentToolRegistry(false);
        $names = array_column($registry->functionDeclarations(), 'name');
        sort($names);

        $this->assertSame(
            [
                'get_consultation_status',
                'get_my_consultations',
                'list_available_slots',
            ],
            $names
        );
        $this->assertNull($registry->get('create_booking_request'));
        $this->assertNull($registry->get('cancel_consultation'));
        $this->assertNull($registry->get('search_knowledge_base'));
    }

    public function testUnknownAndDisabledToolsNeverExecute(): void
    {
        foreach ([
            ['name' => 'unknown_tool', 'category' => AgentToolException::UNKNOWN_TOOL],
            ['name' => 'create_booking_request', 'category' => AgentToolException::DISABLED_TOOL],
        ] as $case) {
            $tool = new RecordingAgentTool();
            $exception = $this->executeExpectingFailure(
                new AgentToolRegistry([$tool]),
                [
                    [
                        'id' => 'call-1',
                        'name' => $case['name'],
                        'arguments' => ['value' => 'safe'],
                    ],
                ]
            );

            $this->assertSame($case['category'], $exception->category());
            $this->assertSame(0, $tool->executionCount);
        }
    }

    public function testDisabledToolExecutionFailsClosedBeforeDispatch(): void
    {
        $tool = new RecordingAgentTool();
        $config = new AgentOrchestrationConfig();
        $config->toolExecutionEnabled = false;
        $executor = $this->executor(
            new AgentToolRegistry([$tool]),
            config: $config
        );

        $exception = $this->toolException(
            fn () => $executor->executeBatch(
                7,
                [[
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'safe'],
                ]],
                0,
                30.0
            )
        );

        $this->assertSame(
            AgentToolException::DISABLED_TOOL,
            $exception->category()
        );
        $this->assertSame(0, $tool->executionCount);
    }

    public function testInvalidMissingAndUnknownArgumentsAreRejected(): void
    {
        foreach ([
            [],
            ['value' => 'valid', 'unexpected' => 'field'],
            ['value' => 10],
        ] as $arguments) {
            $tool = new RecordingAgentTool();
            $exception = $this->executeExpectingFailure(
                new AgentToolRegistry([$tool]),
                [[
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => $arguments,
                ]]
            );

            $this->assertSame(
                AgentToolException::INVALID_ARGUMENTS,
                $exception->category()
            );
            $this->assertSame(0, $tool->executionCount);
        }
    }

    public function testInvalidToolResultIsNotAuditedOrReturned(): void
    {
        $tool = new RecordingAgentTool(['wrong' => 'shape']);
        $audit = $this->createMock(AuditLogService::class);
        $audit->expects($this->never())->method('record');
        $executor = $this->executor(
            new AgentToolRegistry([$tool]),
            audit: $audit
        );

        $exception = $this->toolException(
            fn () => $executor->executeBatch(
                7,
                [[
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'safe'],
                ]],
                0,
                10.0
            )
        );

        $this->assertSame(
            AgentToolException::INVALID_RESULT,
            $exception->category()
        );
        $this->assertSame(1, $tool->executionCount);
    }

    public function testMissingPermissionFailsBeforeExecution(): void
    {
        $tool = new RecordingAgentTool();
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects($this->once())
            ->method('hasRole')
            ->with(
                7,
                'patient',
                $this->isInstanceOf(AgentExecutionDeadline::class)
            )
            ->willReturn(true);
        $authorization->expects($this->once())
            ->method('hasPermission')
            ->with(
                7,
                'appointments.view',
                $this->isInstanceOf(AgentExecutionDeadline::class)
            )
            ->willReturn(false);
        $executor = $this->executor(
            new AgentToolRegistry([$tool]),
            authorization: $authorization
        );

        $exception = $this->toolException(
            fn () => $executor->executeBatch(
                7,
                [[
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'safe'],
                ]],
                0,
                10.0
            )
        );

        $this->assertSame(
            AgentToolException::AUTHORIZATION_DENIED,
            $exception->category()
        );
        $this->assertSame(0, $tool->executionCount);
    }

    public function testWholeBatchIsValidatedBeforeAnyToolExecutes(): void
    {
        $first = new RecordingAgentTool();
        $second = new RecordingAgentTool(toolName: 'other_read');
        $exception = $this->executeExpectingFailure(
            new AgentToolRegistry([$first, $second]),
            [
                [
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'safe'],
                ],
                [
                    'id' => 'call-2',
                    'name' => 'other_read',
                    'arguments' => ['value' => 'safe', 'extra' => true],
                ],
            ]
        );

        $this->assertSame(
            AgentToolException::INVALID_ARGUMENTS,
            $exception->category()
        );
        $this->assertSame(0, $first->executionCount);
        $this->assertSame(0, $second->executionCount);
    }

    public function testCallsExecuteSequentiallyAndReturnValidatedResults(): void
    {
        $order = [];
        $first = new RecordingAgentTool(order: $order);
        $second = new RecordingAgentTool(toolName: 'other_read', order: $order);
        $audit = $this->createMock(AuditLogService::class);
        $audit->expects($this->exactly(2))->method('record')->willReturn(1);
        $executor = $this->executor(
            new AgentToolRegistry([$first, $second]),
            audit: $audit
        );

        $responses = $executor->executeBatch(
            7,
            [
                [
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'first'],
                ],
                [
                    'id' => 'call-2',
                    'name' => 'other_read',
                    'arguments' => ['value' => 'second'],
                ],
            ],
            0,
            10.0
        );

        $this->assertSame(['sample_read', 'other_read'], $order);
        $this->assertSame(['call-1', 'call-2'], array_column($responses, 'id'));
        $this->assertSame(
            ['safe', 'safe'],
            array_column(array_column($responses, 'response'), 'value')
        );
    }

    public function testSequentialToolsRetainTheSameAbsoluteRunDeadline(): void
    {
        $now = 0.0;
        $first = new RecordingAgentTool(
            onExecute: static function () use (&$now): void {
                $now = 4.0;
            }
        );
        $second = new RecordingAgentTool(toolName: 'other_read');
        $executor = $this->executor(
            new AgentToolRegistry([$first, $second]),
            clock: static function () use (&$now): float {
                return $now;
            }
        );

        $executor->executeBatch(
            7,
            [
                [
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'first'],
                ],
                [
                    'id' => 'call-2',
                    'name' => 'other_read',
                    'arguments' => ['value' => 'second'],
                ],
            ],
            0,
            7.0
        );

        $this->assertSame(5.0, $first->deadlines[0]->deadlineAt());
        $this->assertSame(7.0, $second->deadlines[0]->deadlineAt());
    }

    public function testPerResponseAndTotalCallLimitsFailBeforeExecution(): void
    {
        $tool = new RecordingAgentTool();
        $fourCalls = [];
        for ($index = 1; $index <= 4; $index++) {
            $fourCalls[] = [
                'id' => 'call-' . $index,
                'name' => 'sample_read',
                'arguments' => ['value' => 'safe'],
            ];
        }

        foreach ([
            [$fourCalls, 0],
            [array_slice($fourCalls, 0, 3), 6],
        ] as [$calls, $priorCount]) {
            $exception = $this->toolException(
                fn () => $this->executor(
                    new AgentToolRegistry([$tool])
                )->executeBatch(7, $calls, $priorCount, 10.0)
            );
            $this->assertSame(
                AgentToolException::EXECUTION_LIMIT,
                $exception->category()
            );
        }

        $this->assertSame(0, $tool->executionCount);
    }

    public function testToolTimeoutDiscardsTheLateResult(): void
    {
        $now = 0.0;
        $tool = new RecordingAgentTool(
            onExecute: static function () use (&$now): void {
                $now += 5.1;
            }
        );
        $executor = $this->executor(
            new AgentToolRegistry([$tool]),
            clock: static function () use (&$now): float {
                return $now;
            }
        );

        $exception = $this->toolException(
            fn () => $executor->executeBatch(
                7,
                [[
                    'id' => 'call-1',
                    'name' => 'sample_read',
                    'arguments' => ['value' => 'safe'],
                ]],
                0,
                30.0
            )
        );

        $this->assertSame(
            AgentToolException::TOOL_TIMEOUT,
            $exception->category()
        );
    }

    public function testConsultationOwnershipIsCheckedByDomainService(): void
    {
        $appointmentService = $this->createMock(AppointmentService::class);
        $appointmentService->expects($this->once())
            ->method('getAppointmentById')
            ->with(
                41,
                7,
                $this->isInstanceOf(AgentExecutionDeadline::class)
            )
            ->willThrowException(new \DomainException('not owned'));
        $tool = new GetConsultationStatusTool($appointmentService);

        $exception = $this->toolException(
            fn () => $tool->execute(
                7,
                ['consultation_id' => 41],
                AgentExecutionDeadline::forTool(30, 5, static fn (): float => 0)
            )
        );

        $this->assertSame(
            AgentToolException::TOOL_FAILURE,
            $exception->category()
        );
    }

    public function testConsultationListReturnsOnlyMinimalSafeSummary(): void
    {
        $appointmentService = $this->createMock(AppointmentService::class);
        $appointmentService->expects($this->once())
            ->method('getPatientAppointments')
            ->with(
                7,
                null,
                20,
                0,
                $this->isInstanceOf(AgentExecutionDeadline::class)
            )
            ->willReturn([[
                'id' => 41,
                'scheduled_start_at' => '2030-01-02 10:00:00',
                'scheduled_end_at' => '2030-01-02 10:30:00',
                'status' => 'confirmed',
                'consultation_mode' => 'online',
                'doctor_name' => 'Dr Example',
                'reason_for_visit' => 'private clinical text',
                'patient_name' => 'Private Name',
                'consultation_fee' => '90.00',
            ]]);
        $tool = new GetMyConsultationsTool($appointmentService);

        $result = $tool->execute(
            7,
            [],
            AgentExecutionDeadline::forTool(30, 5, static fn (): float => 0)
        );

        $this->assertSame(
            [
                'consultations' => [[
                    'id' => 41,
                    'scheduled_start_at' => '2030-01-02 10:00:00',
                    'scheduled_end_at' => '2030-01-02 10:30:00',
                    'status' => 'confirmed',
                    'consultation_mode' => 'online',
                    'doctor_name' => 'Dr Example',
                ]],
            ],
            $result
        );
    }

    public function testAvailabilityToolRequiresVerifiedActiveDoctor(): void
    {
        $doctorProfileModel = $this->createMock(DoctorProfileModel::class);
        $doctorProfileModel->expects($this->once())
            ->method('findPublicProfile')
            ->with(12)
            ->willReturn(null);
        $availabilityService = $this->createMock(AvailabilitySlotService::class);
        $availabilityService->expects($this->never())
            ->method('getAvailableSlots');
        $tool = new \App\Services\Agent\Tools\ListAvailableSlotsTool(
            $availabilityService,
            $doctorProfileModel
        );

        $exception = $this->toolException(
            fn () => $tool->execute(
                7,
                ['doctor_profile_id' => 12, 'date' => '2030-01-02'],
                AgentExecutionDeadline::forTool(
                    30,
                    5,
                    static fn (): float => 0
                )
            )
        );

        $this->assertSame(
            AgentToolException::TOOL_FAILURE,
            $exception->category()
        );
    }

    private function executeExpectingFailure(
        AgentToolRegistry $registry,
        array $calls
    ): AgentToolException {
        return $this->toolException(
            fn () => $this->executor($registry)->executeBatch(
                7,
                $calls,
                0,
                30.0
            )
        );
    }

    private function executor(
        AgentToolRegistry $registry,
        ?AuthorizationService $authorization = null,
        ?AuditLogService $audit = null,
        ?callable $clock = null,
        ?AgentOrchestrationConfig $config = null
    ): AgentToolExecutor {
        $clock ??= static fn (): float => 0.0;
        if ($authorization === null) {
            $authorization = $this->createStub(AuthorizationService::class);
            $authorization->method('hasRole')->willReturn(true);
            $authorization->method('hasPermission')->willReturn(true);
        }

        return new AgentToolExecutor(
            $registry,
            $authorization,
            $audit ?? $this->createStub(AuditLogService::class),
            new AgentSecurityLogger($this->createStub(LoggerInterface::class)),
            new AgentToolArgumentValidator(),
            new AgentToolResultValidator(),
            $clock,
            $config
        );
    }

    private function toolException(callable $operation): AgentToolException
    {
        try {
            $operation();
        } catch (AgentToolException $exception) {
            return $exception;
        }

        $this->fail('Expected the tool operation to fail safely.');
    }
}

final class RecordingAgentTool implements AgentToolInterface
{
    public int $executionCount = 0;
    public array $deadlines = [];
    private ?array $order;

    public function __construct(
        private readonly array $result = ['value' => 'safe'],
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
        return 'Returns a small safe test result.';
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
        AgentExecutionDeadline $deadline
    ): array
    {
        $this->executionCount++;
        $this->deadlines[] = $deadline;
        if ($this->order !== null) {
            $this->order[] = $this->toolName;
        }
        if (is_callable($this->onExecute)) {
            ($this->onExecute)();
        }

        return $this->result;
    }
}
